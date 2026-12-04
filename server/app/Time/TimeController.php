<?php

namespace App\Time;

use App\Access\Actor;
use App\Data\Team;
use App\Planning\CapacityController;
use App\Planning\Task;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class TimeController
{
    private const MOMENT = 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D';

    public function __construct(private TimeService $time)
    {
    }

    public function active(Request $request): array
    {
        $actor = Actor::working($request);

        return Team::snapshot($actor, fn () => ['timer' => $this->time->active($actor)]);
    }

    public function start(Request $request)
    {
        $actor = Actor::working($request);
        $task = $request->validate(['task_id' => 'required|uuid'])['task_id'];

        return response()->json($this->time->start($actor, $task, $this->key($request)), 201);
    }

    public function stop(Request $request, string $timer)
    {
        $actor = Actor::working($request);
        $this->key($request);

        return response()->json($this->time->stop($actor, $timer));
    }

    public function index(Request $request): array
    {
        $actor = Actor::working($request);
        $filters = $request->validate(['task_id' => 'sometimes|required|uuid', 'from' => 'required_with:to|date_format:Y-m-d',
            'to' => 'required_with:from|date_format:Y-m-d', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $from = $to = null;
        if (isset($filters['from'])) {
            [$fromDate, $toDate] = CapacityController::range($request);
            $from = CarbonImmutable::parse($fromDate, $actor->timezone)->utc();
            $to = CarbonImmutable::parse($toDate, $actor->timezone)->addDay()->utc();
        }

        return Team::snapshot($actor, function () use ($actor, $filters, $from, $to) {
            $entries = $this->time->entries($actor)->when(isset($filters['task_id']), fn ($q) => $q->where('task_id', $filters['task_id']));
            if ($from) {
                $entries->where('start_at', '<', $to)->where(function ($query) use ($from) {
                    $query->where('end_at', '>', $from)->orWhere('start_at', '>=', $from);
                });
            }

            return $entries->orderByDesc('start_at')->orderBy('id')->paginate($filters['per_page'] ?? 50)
                ->through(function ($entry) use ($from, $to) {
                    if ($from) {
                        $entry->period_seconds = TimeService::secondsInPeriod($entry->start_at, $entry->end_at, $from, $to);
                    }

                    return TimeService::entryPayload($entry);
                })->toArray();
        });
    }

    public function save(Request $request, ?string $entry = null)
    {
        $actor = Actor::working($request);
        $data = $request->validate($entry
            ? ['task_id' => 'prohibited', 'start_at' => ['sometimes', 'required', self::MOMENT],
                'end_at' => ['sometimes', 'required', self::MOMENT]]
            : ['task_id' => 'required|uuid', 'start_at' => ['required', self::MOMENT],
                'end_at' => ['required', self::MOMENT]]);
        $saved = Team::snapshot($actor, function () use ($actor, $entry, $data) {
            if ($entry) {
                $previous = $this->time->entries($actor)->where('id', $entry)->lockForUpdate()->first();
                abort_unless($previous, 404);
                abort_if($previous->timer_id, 422, 'Можно редактировать ручные записи.');
                $data = array_replace(['start_at' => TimeService::rfc3339($previous->start_at),
                    'end_at' => TimeService::rfc3339($previous->end_at)], $data);
            } else {
                Task::visible($actor)->findOrFail($data['task_id']);
            }
            $start = $this->moment($data['start_at']);
            $end = $this->moment($data['end_at']);
            abort_unless($end->gt($start), 422, 'Конец записи должен быть позже начала.');
            abort_if($end->getTimestamp() - $start->getTimestamp() > 2147483647, 422, 'Длительность записи превышает допустимую границу.');
            $bounds = ['start_at' => $start, 'end_at' => $end];
            if ($entry) {
                $this->time->entries($actor)->where('id', $entry)->update($bounds);
            } else {
                $entry = (string) Str::uuid();
                DB::table('time_entries')->insert([...$bounds, 'id' => $entry, 'team_id' => $actor->team,
                    'member_id' => $actor->id, 'task_id' => $data['task_id']]);
            }

            return TimeService::entryPayload($this->time->entries($actor)->where('id', $entry)->first());
        });

        return response()->json($saved, $entry ? 200 : 201);
    }

    public function delete(Request $request, string $entry)
    {
        $actor = Actor::working($request);
        Team::snapshot($actor, function () use ($actor, $entry) {
            $query = $this->time->entries($actor)->where('id', $entry);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->timer_id, 422, 'Можно удалять ручные записи.');
            $query->delete();
        });

        return response()->noContent();
    }

    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/^[A-Za-z0-9._:-]{1,160}$/D', $key), 422, 'Укажите ключ Idempotency-Key.');

        return $key;
    }

    private function moment(string $value): CarbonImmutable
    {
        $parsed = date_parse($value);
        abort_if($parsed['warning_count'] || $parsed['error_count'] || abs($parsed['zone']) > 14 * 3600, 422, 'Укажите время RFC 3339.');

        return CarbonImmutable::parse($value)->utc();
    }
}
