<?php

namespace App\Schedule;

use App\Access\Actor;
use App\Data\Team;
use App\Planning\CapacityCalculator;
use App\Planning\CapacityController;
use App\Planning\Task;
use App\Planning\Load;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class ScheduleController
{
    private const REVISION = ['expected_revision' => 'required|integer|min:0'];
    private const INTERVALS = [
        'intervals' => 'present|array|max:672',
        'intervals.*.weekday' => 'required|integer|between:0,6',
        'intervals.*.start_minute' => 'required|integer|between:0,1439|multiple_of:15',
        'intervals.*.end_minute' => 'required|integer|between:15,1440|multiple_of:15',
    ];
    private const CHANGE = [
        'date' => 'required|date_format:Y-m-d',
        'kind' => 'required|in:extra,absence',
        'full_day' => 'required|boolean',
        'start_minute' => 'nullable|integer|between:0,1439|multiple_of:15',
        'end_minute' => 'nullable|integer|between:15,1440|multiple_of:15',
        'task_id' => 'nullable|uuid',
    ];

    public function __construct(private CapacityCalculator $capacity)
    {
    }

    public function index(Request $request): array
    {
        $actor = Actor::working($request);

        return Team::snapshot($actor, fn ($revision) => ['intervals' => $this->weekly($actor)
            ->orderBy('weekday')->orderBy('start_minute')->get(['weekday', 'start_minute', 'end_minute']), 'revision' => $revision]);
    }

    public function changes(Request $request): array
    {
        $actor = Actor::working($request);
        [$from, $to] = CapacityController::range($request);

        return Team::snapshot($actor, fn ($revision) => ['changes' => $this->dates($actor)->whereBetween('date', [$from, $to])
            ->orderBy('date')->orderBy('start_minute')->get(), 'revision' => $revision]);
    }

    public function replace(Request $request): array
    {
        $actor = Actor::working($request);
        $data = $request->validate([...self::INTERVALS, ...self::REVISION]);

        return Team::change($actor, $data['expected_revision'], fn () => $this->writeWeekly($actor, $data['intervals']));
    }

    public function save(Request $request, ?string $change = null)
    {
        $actor = Actor::working($request);
        $revision = $request->validate(self::REVISION)['expected_revision'];
        $result = Team::change($actor, $revision, function () use ($request, $actor, $change) {
            return ['change' => $this->writeChange($actor, $request->all(), $change)];
        });

        return response()->json($result, $change ? 200 : 201);
    }

    public function delete(Request $request, string $change): array
    {
        $actor = Actor::working($request);
        $revision = $request->validate(self::REVISION)['expected_revision'];

        return Team::change($actor, $revision, function () use ($actor, $change) {
            $row = $this->find($actor, $change);
            $this->dates($actor)->where('id', $change)->delete();
            $monday = (new DateTimeImmutable($row->date))->modify('monday this week');

            return ['capacity' => $this->capacity->calculate($actor->id, $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d'))];
        });
    }

    public function preview(Request $request): array
    {
        $actor = Actor::working($request);
        $data = $request->validate([...self::REVISION, 'operation' => 'required|in:template,create,update,delete',
            'change_id' => 'required_if:operation,update,delete|uuid', 'change' => 'required_if:operation,create,update|array',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        [$from, $to] = CapacityController::range($request);

        return Team::snapshot($actor, function ($revision) use ($request, $actor, $data, $from, $to) {
            Team::verify($revision, $data['expected_revision']);
            $before = $this->capacity->calculate($actor->id, $from, $to);
            if ($data['operation'] === 'template') {
                $intervals = $request->validate(self::INTERVALS)['intervals'];
                $this->validateWeekly($actor, $intervals);
                $previous = $this->dates($actor)->whereBetween('date', [$from, $to])->get();
            } else {
                $intervals = $this->weekly($actor)->get();
                $id = $data['change_id'] ?? null;
                $previous = $this->dates($actor)->when($id, fn ($query) => $query->where('id', '!=', $id))
                    ->whereBetween('date', [$from, $to])->get();
                if ($data['operation'] === 'delete') {
                    $this->find($actor, $id);
                } else {
                    $values = $this->validateChange($actor, $request->input('change', []), $id);
                    $previous->push((object) $values);
                }
            }

            $templates = collect($intervals)->map(fn ($row) => (object) $row)->groupBy('weekday');
            $changes = $previous->groupBy('date');
            $after = array_map(function ($row) use ($templates, $changes) {
                $weekday = (int) (new DateTimeImmutable($row['date']))->format('N') - 1;
                $work = CapacityCalculator::forDate($templates->get($weekday, []), $changes->get($row['date'], []));

                return ['date' => $row['date'], 'intervals' => $work,
                    ...Load::of(Intervals::minutes($work), $row['planned_minutes'])];
            }, $before['days']);

            return ['revision' => $revision, 'before' => $before, 'after' => ['days' => $after, 'total' => Load::total($after)]];
        });
    }

    private function weekly(Actor $actor)
    {
        return DB::table('weekly_intervals')->where('member_id', $actor->id);
    }

    private function dates(Actor $actor)
    {
        return DB::table('date_changes')->where(['team_id' => $actor->team, 'member_id' => $actor->id]);
    }

    private function find(Actor $actor, string $id): object
    {
        $row = $this->dates($actor)->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function validateWeekly(Actor $actor, array $intervals): void
    {
        $days = collect($intervals)->groupBy('weekday');
        $ranges = fn ($rows) => $rows->map(fn ($row) => [(int) $row['start_minute'], (int) $row['end_minute']])->all();
        try {
            foreach ($days as $rows) {
                Intervals::ordered($ranges($rows));
            }
            $extras = $this->dates($actor)->where('kind', 'extra')->get()->groupBy('date');
            foreach ($extras as $date => $extra) {
                $weekday = (int) (new DateTimeImmutable($date))->format('N') - 1;
                Intervals::ordered([...$ranges($days->get($weekday, collect())), ...$ranges($extra->map(fn ($row) => (array) $row))]);
            }
        } catch (\DomainException $error) {
            throw new HttpException(422, isset($date) ? 'Недельный шаблон пересекается с разовыми часами на '.$date.'.' : $error->getMessage());
        }
    }

    private function writeWeekly(Actor $actor, array $intervals): array
    {
        $this->validateWeekly($actor, $intervals);
        $this->weekly($actor)->delete();
        DB::table('weekly_intervals')->insert(array_map(fn ($row) => [
            'id' => (string) Str::uuid(), 'member_id' => $actor->id,
            'weekday' => $row['weekday'], 'start_minute' => $row['start_minute'], 'end_minute' => $row['end_minute'],
        ], $intervals));

        return ['intervals' => $intervals];
    }

    private function validateChange(Actor $actor, array $input, ?string $id): array
    {
        $previous = $id ? $this->find($actor, $id) : null;
        $data = validator(array_replace((array) $previous, $input), self::CHANGE)->validate();
        if (isset($data['task_id']) && $data['task_id'] !== $previous?->task_id) {
            abort_unless(Task::where(['team_id' => $actor->team, 'assignee_id' => $actor->id])->whereKey($data['task_id'])->exists(),
                422, 'Выберите свою задачу.');
        }

        $full = (bool) $data['full_day'];
        abort_if($full && $data['kind'] !== 'absence', 422, 'Весь день можно задать для отсутствия.');
        $data = [...$data, 'full_day' => $full, 'task_id' => $data['task_id'] ?? null,
            'start_minute' => $full ? null : ($data['start_minute'] ?? null), 'end_minute' => $full ? null : ($data['end_minute'] ?? null)];
        if (!$full) {
            abort_if($data['start_minute'] === null || $data['end_minute'] === null, 422, 'Укажите начало и конец интервала.');
            $ranges = [[(int) $data['start_minute'], (int) $data['end_minute']]];
            if ($data['kind'] === 'extra') {
                $weekday = (int) (new DateTimeImmutable($data['date']))->format('N') - 1;
                $scheduled = $this->weekly($actor)->where('weekday', $weekday)->get();
                $extras = $this->dates($actor)->where(['kind' => 'extra', 'date' => $data['date']])
                    ->when($id, fn ($query) => $query->where('id', '!=', $id))->get();
                foreach ($scheduled->concat($extras) as $row) {
                    $ranges[] = [$row->start_minute, $row->end_minute];
                }
            }
            try {
                Intervals::ordered($ranges);
            } catch (\DomainException $error) {
                throw new HttpException(422, $error->getMessage());
            }
        }

        return $data;
    }

    private function writeChange(Actor $actor, array $input, ?string $id): object
    {
        $values = $this->validateChange($actor, $input, $id);
        $id ??= (string) Str::uuid();
        DB::table('date_changes')->updateOrInsert(['id' => $id], [...$values, 'member_id' => $actor->id, 'team_id' => $actor->team]);

        return $this->find($actor, $id);
    }
}
