<?php

namespace App\Planning;

use App\Access\Actor;
use App\Data\ApiError;
use App\Data\Team;
use Closure;

final readonly class PlanService
{
    public function __construct(private CapacityCalculator $capacity)
    {
    }

    public function preview(Actor $actor, ?string $id, array $input, int $expected, ?string $from = null, bool $isRecommendation = false): array
    {
        return Team::snapshot($actor, function ($revision) use ($actor, $id, $input, $expected, $from, $isRecommendation) {
            Team::verify($revision, $expected);
            $original = $this->find($actor, $id);
            $draft = TaskDraft::parse($actor, $input, $original);

            return $this->compare($revision, $original, $draft, $isRecommendation, $from);
        });
    }

    public function apply(Actor $actor, ?string $id, array $input, int $expected): array
    {
        return $this->write($actor, $expected, fn () => [$id, $input]);
    }

    public function write(Actor $actor, int $expected, Closure $resolve, bool $isRecommendation = false): array
    {
        return Team::change($actor, $expected, function ($revision) use ($actor, $resolve, $isRecommendation) {
            [$id, $input] = $resolve();
            $original = $this->find($actor, $id);
            $draft = TaskDraft::parse($actor, $input, $original);
            $preview = $this->compare($revision, $original, $draft, $isRecommendation);
            if (!$preview['allowed']) {
                throw new ApiError(422, 'growing_deficit', 'Рекомендация увеличивает дефицит одного из дней.');
            }
            $task = $original ?? new Task;
            $task->team_id = $actor->team;
            $task->fill($draft)->save();
            $task->days()->delete();
            $task->days()->createMany($draft['days']);
            $saved = Task::withFact()->with('days')->findOrFail($task->id);

            return ['task' => $saved->payload(), 'warnings' => $preview['warnings'], 'affected' => $preview['affected']];
        });
    }

    private function find(Actor $actor, ?string $id): ?Task
    {
        return $id ? Task::visible($actor)->with('days')->findOrFail($id) : null;
    }

    private function compare(int $revision, ?Task $original, array $draft, bool $isRecommendation, ?string $from = null): array
    {
        $old = $original?->days->pluck('planned_minutes', 'date')->all() ?? [];
        $new = array_column($draft['days'], 'planned_minutes', 'date');
        $member = $draft['assignee_id'];
        $oldMember = $original?->assignee_id;
        $datesByMember = [];
        if ($oldMember === $member) {
            $union = array_unique([...array_keys($old), ...array_keys($new)]);
            $datesByMember[$member] = array_filter($union, fn ($date) => ($old[$date] ?? 0) !== ($new[$date] ?? 0));
        } else {
            $datesByMember[$member] = array_keys(array_filter($new));
            if ($oldMember) {
                $datesByMember[$oldMember] = array_keys(array_filter($old));
            }
        }
        $rows = [];
        $warnings = [];
        $allowed = true;
        foreach ($datesByMember as $id => $dates) {
            sort($dates);
            $metrics = $this->capacity->dates($id, $dates);
            foreach ($metrics as $day) {
                $date = $day['date'];
                $removed = $id === $oldMember ? ($old[$date] ?? 0) : 0;
                $added = $id === $member ? ($new[$date] ?? 0) : 0;
                $before = Load::of($day['available_minutes'], $day['planned_minutes']);
                $after = Load::of($day['available_minutes'], $day['planned_minutes'] - $removed + $added);
                $blocked = $isRecommendation && $after['deficit_minutes'] > $before['deficit_minutes'];
                if ($blocked) {
                    $allowed = false;
                }
                if ($after['deficit_minutes'] > 0) {
                    $warnings[] = ['member_id' => $id, 'date' => $date, 'code' => $blocked ? 'growing_deficit' : 'daily_deficit',
                        'deficit_minutes' => $after['deficit_minutes']];
                }
                $rows[] = ['member_id' => $id, 'date' => $date, 'before' => $before, 'after' => $after];
            }
        }
        $deadline = null;
        if ($from && $from <= $draft['due_date']) {
            abort_if(strtotime($draft['due_date']) - strtotime($from) > 366 * 86400, 422, 'Выберите начало расчёта ближе к сроку задачи.');
            $capacity = $this->capacity->calculate($member, $from, $draft['due_date']);
            $before = $capacity['total'];
            $inside = fn ($minutes, $date) => $date >= $from && $date <= $draft['due_date'];
            $removed = $oldMember === $member ? array_sum(array_filter($old, $inside, ARRAY_FILTER_USE_BOTH)) : 0;
            $added = array_sum(array_filter($new, $inside, ARRAY_FILTER_USE_BOTH));
            $after = Load::of($before['available_minutes'], $before['planned_minutes'] - $removed + $added);
            $byDate = array_column(array_filter($rows, fn ($row) => $row['member_id'] === $member), 'after', 'date');
            $deadline = ['before' => $before, 'after' => $after, 'days' => array_map(
                fn ($day) => ['date' => $day['date'], 'before' => $day, 'after' => $byDate[$day['date']] ?? $day],
                $capacity['days']
            )];
            if ($after['deficit_minutes']) {
                $warnings[] = ['member_id' => $member, 'code' => 'period_deficit', 'deficit_minutes' => $after['deficit_minutes']];
            }
        }

        return ['base_revision' => $revision, 'allowed' => $allowed, 'affected' => $rows, 'warnings' => $warnings, 'deadline' => $deadline];
    }
}
