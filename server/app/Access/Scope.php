<?php

namespace App\Access;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Scope
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->session()->get('user_id');
        abort_unless($user, 401);
        $member = DB::table('members')
            ->join('teams', 'teams.id', '=', 'members.team_id')
            ->where('members.user_id', $user)
            ->where('members.team_id', $request->session()->get('team_id'))
            ->first(['members.id', 'members.team_id', 'teams.timezone']);
        abort_unless($member, 403);
        $roles = DB::table('member_roles')->where('member_id', $member->id)->pluck('role_code')->all();
        $request->attributes->set(Actor::class, new Actor($member->id, $member->team_id, $member->timezone, $roles));

        return $next($request);
    }
}
