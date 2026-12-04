<?php

namespace App\Data;

use App\Access\Actor;
use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class Team extends Model
{
    use HasUuids;

    public $timestamps = false;

    public static function verify(int $current, int $expected): void
    {
        if ($current !== $expected) {
            throw new ApiError(409, 'stale_plan', 'План изменился. Откройте свежий расчёт.');
        }
    }

    public static function change(Actor $actor, ?int $expected, Closure $write): array
    {
        return DB::transaction(function () use ($actor, $expected, $write) {
            $team = self::whereKey($actor->team)->lockForUpdate()->firstOrFail();
            self::verifyRoles($actor);
            if ($expected !== null) {
                self::verify($team->plan_revision, $expected);
            }
            $result = $write($team->plan_revision);
            $team->increment('plan_revision');

            return [...$result, 'revision' => $team->plan_revision];
        }, 3);
    }

    private static function verifyRoles(Actor $actor): void
    {
        $roles = DB::table('member_roles')->where('member_id', $actor->id)->pluck('role_code')->all();
        $expectedRoles = $actor->roles;
        sort($roles);
        sort($expectedRoles);
        abort_if($roles !== $expectedRoles, 403);
    }

    public static function snapshot(Actor $actor, Closure $read): mixed
    {
        return DB::transaction(function () use ($actor, $read) {
            $team = self::whereKey($actor->team)->sharedLock()->firstOrFail();
            self::verifyRoles($actor);

            return $read($team->plan_revision);
        });
    }
}
