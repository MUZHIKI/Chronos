<?php

namespace App\Planning;

use App\Access\Actor;

final class TaskDraft
{
    public const RULES = [
        'title' => 'required|string|max:150',
        'description' => 'required|string|max:10000',
        'assignee_id' => 'required|uuid',
        'estimate_minutes' => 'required|integer|min:15|max:2147483640|multiple_of:15',
        'due_date' => 'required|date_format:Y-m-d',
        'priority_code' => 'required|in:low,medium,high',
        'status_code' => 'required|in:planned,active,done',
        'days' => 'required|array',
        'days.*.date' => 'required|date_format:Y-m-d|distinct',
        'days.*.planned_minutes' => 'required|integer|min:0|max:2147483640|multiple_of:15',
    ];

    public static function parse(Actor $actor, array $input, ?Task $original): array
    {
        $prior = $original ? [...$original->only($original->getFillable()), 'days' => $original->days->toArray()] : [];
        $draft = validator(array_replace($prior, $input), self::RULES)->validate();
        $draft['assignee_id'] = strtolower($draft['assignee_id']);
        abort_unless($actor->allows($draft['assignee_id']), 403);
        abort_unless($actor->workers()->where('id', $draft['assignee_id'])->exists(), 404);

        $draft['days'] = array_map(fn ($row) => ['date' => $row['date'], 'planned_minutes' => (int) $row['planned_minutes']], $draft['days']);
        if ($error = self::problem($draft)) {
            abort(422, $error);
        }

        return $draft;
    }

    public static function problem(array $draft): ?string
    {
        if (array_sum(array_column($draft['days'], 'planned_minutes')) !== (int) $draft['estimate_minutes']) {
            return 'Сумма дневного плана должна совпадать с оценкой.';
        }
        foreach ($draft['days'] as $day) {
            if ($day['date'] > $draft['due_date']) {
                return 'День плана '.$day['date'].' позже срока задачи.';
            }
        }

        return null;
    }
}
