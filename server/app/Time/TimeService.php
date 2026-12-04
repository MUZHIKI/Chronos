<?php

namespace App\Time;

use App\Access\Actor;
use App\Data\ApiError;
use App\Data\Team;
use App\Planning\Task;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TimeService
{
    public function active(Actor $actor): ?object
    {
        $timer = $this->timers($actor)->whereNull('stopped_at')->first();

        return $timer ? $this->timerPayload($timer) : null;
    }

    public function start(Actor $actor, string $taskId, string $key): object
    {
        return Team::snapshot($actor, function () use ($actor, $taskId, $key) {
            $user = $this->lockOwner($actor);
            $existing = $this->timers($actor)->where('start_key', $key)->first();
            if ($existing) {
                if ($existing->task_id !== strtolower($taskId)) {
                    throw new ApiError(409, 'key_conflict', 'Этот ключ уже использован для другой задачи.');
                }

                return $this->timerPayload($existing, starting: true);
            }
            Task::visible($actor)->findOrFail($taskId);
            if (DB::table('timers')->where('user_id', $user)->whereNull('stopped_at')->exists()) {
                throw new ApiError(409, 'active_timer', 'У вашей учётной записи уже работает таймер. Проверьте раздел учёта времени своих команд.');
            }
            $id = (string) Str::uuid();
            DB::table('timers')->insert(['id' => $id, 'team_id' => $actor->team, 'member_id' => $actor->id,
                'task_id' => $taskId, 'user_id' => $user, 'start_key' => $key, 'started_at' => now()]);

            return $this->timerPayload($this->timers($actor)->where('id', $id)->first());
        });
    }

    public function stop(Actor $actor, string $timerId): object
    {
        return Team::snapshot($actor, function () use ($actor, $timerId) {
            $this->lockOwner($actor);
            $timer = $this->timers($actor)->where('id', $timerId)->first();
            abort_unless($timer, 404);
            $entries = $this->entries($actor)->where('timer_id', $timerId);
            if (!$timer->stopped_at) {
                $end = now()->max($timer->started_at);
                $this->timers($actor)->where('id', $timerId)->update(['stopped_at' => $end]);
                DB::table('time_entries')->insert(['id' => (string) Str::uuid(), 'team_id' => $actor->team,
                    'member_id' => $actor->id, 'task_id' => $timer->task_id, 'timer_id' => $timerId,
                    'start_at' => $timer->started_at, 'end_at' => $end]);
            }

            return self::entryPayload($entries->first());
        });
    }

    public function entries(Actor $actor)
    {
        return DB::table('time_entries')->where(['team_id' => $actor->team, 'member_id' => $actor->id]);
    }

    public static function entryPayload(object $entry): object
    {
        $entry->start_at = self::rfc3339($entry->start_at);
        $entry->end_at = self::rfc3339($entry->end_at);
        $entry->duration_minutes = intdiv($entry->duration_seconds, 60);

        return $entry;
    }

    public static function rfc3339(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp)->utc()->toRfc3339String();
    }

    public static function secondsInPeriod(string $start, string $end, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $begin = CarbonImmutable::parse($start)->max($from)->getTimestamp();
        $finish = CarbonImmutable::parse($end)->min($to)->getTimestamp();

        return max(0, $finish - $begin);
    }

    private function lockOwner(Actor $actor): string
    {
        $id = DB::table('members')->where('id', $actor->id)->value('user_id');
        DB::table('users')->where('id', $id)->lockForUpdate()->first(['id']);

        return $id;
    }

    private function timers(Actor $actor)
    {
        return DB::table('timers')->where(['team_id' => $actor->team, 'member_id' => $actor->id]);
    }

    private function timerPayload(object $timer, bool $starting = false): object
    {
        unset($timer->start_key, $timer->user_id);
        $timer->started_at = self::rfc3339($timer->started_at);
        $timer->stopped_at = !$starting && $timer->stopped_at ? self::rfc3339($timer->stopped_at) : null;

        return $timer;
    }
}
