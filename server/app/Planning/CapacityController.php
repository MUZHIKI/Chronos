<?php

namespace App\Planning;

use App\Access\Actor;
use App\Data\Team;
use Illuminate\Http\Request;

final readonly class CapacityController
{
    public function __construct(private CapacityCalculator $capacity)
    {
    }

    public static function range(Request $request): array
    {
        $range = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        abort_if(strtotime($range['to']) - strtotime($range['from']) > 366 * 86400, 422, 'Выберите период не длиннее 367 дней.');

        return [$range['from'], $range['to']];
    }

    public function personal(Request $request): array
    {
        $actor = Actor::working($request);
        $member = $request->validate(['member_id' => 'sometimes|required|uuid'])['member_id'] ?? $actor->id;
        abort_unless($actor->allows($member), 403);
        [$from, $to] = self::range($request);

        return Team::snapshot($actor, function ($revision) use ($actor, $member, $from, $to) {
            abort_unless($actor->workers()->where('id', $member)->exists(), 404);

            return [...$this->capacity->calculate($member, $from, $to), 'revision' => $revision];
        });
    }

    public function team(Request $request): array
    {
        $actor = Actor::from($request, 'manager');
        [$from, $to] = self::range($request);

        return Team::snapshot($actor, fn ($revision) => [
            'members' => $actor->workers()->orderBy('id')->pluck('id')
                ->map(fn ($member) => $this->capacity->calculate($member, $from, $to)),
            'revision' => $revision,
        ]);
    }
}
