<?php

namespace App\Schedule;

final class Intervals
{
    public static function ordered(array $intervals): array
    {
        sort($intervals);
        $previousEnd = 0;
        foreach ($intervals as [$start, $end]) {
            if ($start < 0 || $end > 1440 || $start >= $end || $start % 15 || $end % 15) {
                throw new \DomainException('Укажите интервалы с шагом 15 минут. Начало должно быть раньше конца.');
            }
            if ($start < $previousEnd) {
                throw new \DomainException('Рабочие интервалы пересекаются.');
            }
            $previousEnd = $end;
        }

        return $intervals;
    }

    public static function available(array $work, array $absences): array
    {
        sort($absences);
        $result = [];
        foreach ($work as [$start, $end]) {
            $cursor = $start;
            foreach ($absences as [$from, $to]) {
                if ($to <= $cursor) {
                    continue;
                }
                if ($from >= $end) {
                    break;
                }
                if ($cursor < $from) {
                    $result[] = [$cursor, $from];
                }
                $cursor = $to;
            }
            if ($cursor < $end) {
                $result[] = [$cursor, $end];
            }
        }
        sort($result);

        return $result;
    }

    public static function minutes(array $intervals): int
    {
        return array_sum(array_map(fn ($interval) => $interval[1] - $interval[0], $intervals));
    }
}
