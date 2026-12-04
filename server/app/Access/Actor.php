<?php

namespace App\Access;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class Actor
{
    public function __construct(public string $id, public string $team, public string $timezone, public array $roles)
    {
    }

    public static function from(Request $request, string ...$required): self
    {
        $actor = $request->attributes->get(self::class);
        abort_if($required && !array_intersect($required, $actor->roles), 403);

        return $actor;
    }

    public function manager(): bool
    {
        return in_array('manager', $this->roles, true);
    }

    public function allows(string $member): bool
    {
        return $this->manager() || $this->id === strtolower($member);
    }

    public function workers()
    {
        return DB::table('members')->where('team_id', $this->team)->whereExists(
            fn ($query) => $query->from('member_roles')->whereColumn('member_roles.member_id', 'members.id')
                ->whereIn('role_code', ['employee', 'manager'])
        );
    }

    public static function working(Request $request): self
    {
        return self::from($request, 'employee', 'manager');
    }
}
