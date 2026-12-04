<?php

namespace App\Planning;

final class Load
{
    public static function of(int $available, int $planned): array
    {
        $remaining = $available - $planned;
        $percent = $available ? $planned * 100 / $available : null;
        $tone = match (true) {
            $percent === null => $planned > 0 ? 'red' : 'none',
            $percent < 50 => 'green',
            $percent <= 100 => 'yellow',
            default => 'red',
        };

        return [
            'available_minutes' => $available, 'planned_minutes' => $planned, 'remaining_minutes' => $remaining,
            'free_minutes' => max(0, $remaining), 'deficit_minutes' => max(0, -$remaining),
            'percent' => $percent, 'tone' => $tone,
        ];
    }

    public static function total(array $days): array
    {
        return [
            ...self::of(array_sum(array_column($days, 'available_minutes')), array_sum(array_column($days, 'planned_minutes'))),
            'daily_deficit_minutes' => array_sum(array_column($days, 'deficit_minutes')),
        ];
    }
}
