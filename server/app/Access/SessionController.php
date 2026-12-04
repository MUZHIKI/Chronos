<?php

namespace App\Access;

use App\Data\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SessionController
{
    public function signIn(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:254',
            'password' => 'required|string|max:200',
            'team_id' => 'sometimes|required|uuid',
        ]);
        $email = mb_strtolower($data['email']);
        $identifier = hash('sha256', $email);
        $user = DB::transaction(function () use ($identifier, $email, $data) {
            DB::table('login_attempts')->insertOrIgnore(['identifier' => $identifier]);
            $query = DB::table('login_attempts')->where('identifier', $identifier);
            $attempt = $query->lockForUpdate()->first();
            $now = now();
            if ($attempt->locked_until && $now->lt($attempt->locked_until)) {
                return max(1, (int) $now->diffInSeconds($attempt->locked_until));
            }

            $user = DB::table('users')->where('email', $email)->first();
            $dummyHash = '$2y$12$FHstrRIBnCqAntct7o/oKOs9dbpt.nWIe.1lHqmt0V4eHBc/GzNRK';
            $valid = password_verify($data['password'], $user->password ?? $dummyHash);
            if (!$valid || !$user) {
                $failures = ($attempt->locked_until ? 0 : $attempt->failures) + 1;
                $locked = $failures >= 5;
                $query->update(['failures' => $failures, 'locked_until' => $locked ? $now->copy()->addMinutes(15) : null]);

                return $locked ? 900 : null;
            }

            $query->delete();

            return $user;
        });
        if (is_int($user)) {
            throw new ApiError(429, 'locked', 'Вход заблокирован после пяти ошибок.', ['Retry-After' => (string) $user]);
        }
        if (!$user) {
            throw new ApiError(401, 'invalid_credentials', 'Неверный email или пароль.');
        }
        $teams = DB::table('members')->where('user_id', $user->id);
        $team = isset($data['team_id'])
            ? $teams->where('team_id', $data['team_id'])->value('team_id')
            : $teams->orderBy('team_id')->value('team_id');
        abort_if(isset($data['team_id']) && !$team, 403);
        return $this->open($request, $user->id, $team);
    }

    public function show(Request $request): array
    {
        $id = $request->session()->get('user_id');
        abort_unless($id, 401);
        $user = DB::table('users')->where('id', $id)->first(['id', 'name', 'email']);
        abort_unless($user, 401);
        $teams = DB::table('teams')->join('members', 'members.team_id', '=', 'teams.id')
            ->where('members.user_id', $id)->orderBy('teams.name')
            ->get(['teams.id', 'teams.name', 'teams.timezone']);
        $team = $teams->firstWhere('id', $request->session()->get('team_id'));
        $member = $team ? DB::table('members')->where(['team_id' => $team->id, 'user_id' => $id])->value('id') : null;

        return ['user' => $user, 'member_id' => $member, 'team' => $team, 'teams' => $teams,
            'role_codes' => $member ? DB::table('member_roles')->where('member_id', $member)->pluck('role_code') : []];
    }

    public function selectTeam(Request $request): array
    {
        $user = $request->session()->get('user_id');
        abort_unless($user, 401);
        $team = $request->validate(['team_id' => 'required|uuid'])['team_id'];
        abort_unless(DB::table('members')->where(['user_id' => $user, 'team_id' => $team])->exists(), 403);
        return $this->open($request, $user, $team);
    }

    public function open(Request $request, string $user, ?string $team): array
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(['user_id' => $user, 'team_id' => $team]);

        return $this->show($request);
    }

    public function signOut(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
