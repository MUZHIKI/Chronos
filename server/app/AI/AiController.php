<?php

namespace App\AI;

use App\Access\Actor;
use App\Data\ApiError;
use App\Data\Team;
use App\Planning\CapacityCalculator;
use App\Planning\PlanService;
use App\Planning\RecommendedPlan;
use App\Planning\Task;
use App\Time\TimeService;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class AiController
{
    public function __construct(private AiGateway $gateway, private PlanService $plans, private CapacityCalculator $capacity)
    {
    }

    public function estimate(Request $request): array
    {
        $actor = Actor::working($request);
        $data = $request->validate(['description' => 'required|string|max:10000', 'task_id' => 'nullable|uuid']);
        $id = $data['task_id'] ?? null;
        $context = Team::snapshot($actor, function () use ($actor, $id, $data) {
            $tasks = Task::visible($actor);
            if ($id) {
                (clone $tasks)->findOrFail($id);
            }
            $completed = $tasks->where('status_code', 'done')->when($id, fn ($query) => $query->whereKeyNot($id))
                ->withFact()->orderByDesc('due_date')->limit(10)->get()->map(fn (Task $task) => [
                    'estimate_minutes' => $task->estimate_minutes, 'actual_minutes' => intdiv($task->actual_seconds, 60),
                ])->all();

            return ['description' => AiGateway::description($data['description']), 'completed_tasks' => $completed];
        });

        return $this->gateway->estimate($context);
    }

    public function recommend(Request $request)
    {
        $actor = Actor::from($request, 'manager');
        $data = $request->validate(['task_id' => 'required|uuid', 'date' => 'required|date_format:Y-m-d',
            'expected_revision' => 'required|integer|min:0', 'kind' => 'sometimes|required|in:move,reassign']);
        $kind = $data['kind'] ?? 'move';
        $date = $data['date'];
        $id = $data['task_id'];
        $expected = (int) $data['expected_revision'];
        [$task, $members, $context] = Team::snapshot($actor, function ($revision) use ($actor, $kind, $id, $date, $expected) {
            Team::verify($revision, $expected);
            $task = Task::visible($actor)->with('days')->findOrFail($id);
            $days = $task->days->pluck('planned_minutes', 'date')->all();
            abort_unless(($days[$date] ?? 0) > 0, 422, 'На эту дату у задачи нет плановых часов.');
            $dayLoad = $this->capacity->dates($task->assignee_id, [$date])[0];
            abort_unless($dayLoad['deficit_minutes'] > 0, 422, 'На эту дату у исполнителя нет перегрузки.');
            $members = $actor->workers()->where('id', '!=', $task->assignee_id)->orderBy('id')->pluck('id')->values()->all();
            $candidateIds = $kind === 'reassign' ? $members : [];
            abort_if($kind === 'reassign' && !$candidateIds, 422, 'В команде нет другого исполнителя.');
            $candidates = [];
            foreach ($candidateIds as $index => $member) {
                $candidates[] = ['candidate' => $index, 'days' => $this->capacity->dates($member, array_keys($days))];
            }
            $end = min($task->due_date, (new DateTimeImmutable($date))->modify('+13 days')->format('Y-m-d'));
            $current = $this->capacity->calculate($task->assignee_id, $date, $end);

            return [$task, $members, [
                'kind' => $kind, 'source_date' => $date, 'due_date' => $task->due_date, 'priority_code' => $task->priority_code,
                'task_days' => $days, 'current' => $current['days'], 'candidates' => $candidates,
            ]];
        });
        $answer = $this->gateway->recommend($context);
        if ($kind === 'move') {
            $target = $answer['target_date'];
            validator(['date' => $target], ['date' => 'required|date_format:Y-m-d'])->validate();
            abort_if($target === $date, 422, 'Рекомендация оставляет часы в исходном дне.');
            $days = $task->days->pluck('planned_minutes', 'date')->all();
            $days[$target] = ($days[$target] ?? 0) + $days[$date];
            unset($days[$date]);
            $items = [];
            foreach ($days as $day => $minutes) {
                $items[] = ['date' => $day, 'planned_minutes' => $minutes];
            }
            $patch = ['days' => $items];
        } else {
            $assignee = $members[$answer['candidate']] ?? null;
            abort_unless($assignee, 422, 'Предложенный исполнитель недоступен.');
            $patch = ['assignee_id' => $assignee];
        }

        try {
            $validation = $this->plans->preview($actor, $id, $patch, $expected, new RecommendedPlan);
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 422) {
                throw $error;
            }
            $validation = ['base_revision' => $expected, 'allowed' => false, 'warnings' => [], 'affected' => [],
                'reason' => $error->getMessage()];
        }

        $proposal = Team::snapshot($actor, function ($revision) use ($expected, $actor, $id, $kind, $patch, $answer, $validation) {
            Team::verify($revision, $expected);
            $row = ['id' => (string) Str::uuid(), 'team_id' => $actor->team, 'member_id' => $actor->id, 'task_id' => $id,
                'kind' => $kind, 'base_revision' => $revision, 'expires_at' => now()->addMinutes(15),
                'patch' => json_encode($patch, JSON_THROW_ON_ERROR), 'explanation' => $answer['explanation']];
            DB::table('plan_proposals')->insert($row);

            return ['id' => $row['id'], 'task_id' => $id, 'kind' => $kind, 'base_revision' => $revision,
                'expires_at' => TimeService::rfc3339($row['expires_at']->toRfc3339String()), 'patch' => $patch,
                'explanation' => $row['explanation'], 'validation' => $validation];
        });

        return response()->json($proposal, 201);
    }

    public function confirm(Request $request, string $proposal): array
    {
        $actor = Actor::from($request, 'manager');
        $data = $request->validate(['expected_revision' => 'required|integer|min:0', 'confirmed' => 'required|accepted']);
        $expected = (int) $data['expected_revision'];

        return $this->plans->write($actor, $expected, new RecommendedPlan, function () use ($actor, $proposal, $expected) {
            $row = DB::table('plan_proposals')->where(['id' => $proposal, 'team_id' => $actor->team, 'member_id' => $actor->id])->first();
            abort_unless($row, 404);
            Team::verify($expected, $row->base_revision);
            if (now()->gte($row->expires_at)) {
                throw new ApiError(409, 'proposal_expired', 'Срок рекомендации истёк. Запросите её заново.');
            }

            return [$row->task_id, json_decode($row->patch, true, 16, JSON_THROW_ON_ERROR)];
        });
    }
}
