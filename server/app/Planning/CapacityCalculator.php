<?php

namespace App\Planning;

use App\Schedule\Intervals;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class CapacityCalculator
{
    public function calculate(string $member, string $from, string $to): array
    {
        $dates = [];
        for ($date = new DateTimeImmutable($from); $date->format('Y-m-d') <= $to; $date = $date->modify('+1 day')) {
            $dates[] = $date->format('Y-m-d');
        }
        $days = $this->dates($member, $dates);

        return ['member_id' => $member, 'days' => $days, 'total' => Load::total($days)];
    }

    public function dates(string $member, array $dates): array
    {
        if (!$dates) {
            return [];
        }
        $weeks = DB::table('weekly_intervals')->where('member_id', $member)->orderBy('start_minute')->get()->groupBy('weekday');
        $changes = DB::table('date_changes')->where('member_id', $member)->whereIn('date', $dates)->get()->groupBy('date');
        $planned = DB::table('tasks')->join('task_days', 'tasks.id', '=', 'task_days.task_id')
            ->where('assignee_id', $member)->whereIn('date', $dates)->groupBy('date')
            ->selectRaw('date, sum(planned_minutes) as minutes')->pluck('minutes', 'date');
        $days = [];
        foreach ($dates as $key) {
            $weekday = (int) (new DateTimeImmutable($key))->format('N') - 1;
            $intervals = self::forDate($weeks->get($weekday, []), $changes->get($key, []));
            $days[] = ['date' => $key, 'intervals' => $intervals,
                ...Load::of(Intervals::minutes($intervals), $planned->get($key, 0))];
        }

        return $days;
    }

    public static function forDate(iterable $weekly, iterable $changes): array
    {
        $work = [];
        $absences = [];
        foreach ($weekly as $row) {
            $work[] = [$row->start_minute, $row->end_minute];
        }
        foreach ($changes as $change) {
            if ($change->kind === 'extra') {
                $work[] = [$change->start_minute, $change->end_minute];
            } else {
                $absences[] = $change->full_day ? [0, 1440] : [$change->start_minute, $change->end_minute];
            }
        }

        return Intervals::available($work, $absences);
    }
}
