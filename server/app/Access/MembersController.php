<?php

namespace App\Access;

use App\Data\ApiError;
use App\Data\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MembersController
{
    private const ROLES = ['role_codes' => 'required|array|min:1|max:3', 'role_codes.*' => 'required|distinct|in:employee,manager,admin'];

    public function index(Request $request): array
    {
        $actor = Actor::from($request);
        $admin = in_array('admin', $actor->roles, true);
        $members = $admin ? DB::table('members')->where('members.team_id', $actor->team) : $actor->workers();
        if (!$admin && !$actor->manager()) {
            $members->where('members.id', $actor->id);
        }
        $fields = ['members.id', 'users.name'];
        if ($admin) {
            $fields[] = 'users.email';
        }
        $members = $members->join('users', 'users.id', '=', 'members.user_id')->orderBy('users.name')->get($fields);
        $roles = DB::table('member_roles')->whereIn('member_id', $members->pluck('id'))->get()->groupBy('member_id');

        return ['data' => $members->map(fn ($member) => [...(array) $member,
            'role_codes' => $roles->get($member->id)?->pluck('role_code') ?? []])];
    }

    public function roles(Request $request, string $member): array
    {
        $actor = Actor::from($request, 'admin');
        $roles = $request->validate(self::ROLES)['role_codes'];

        return Team::change($actor, null, function () use ($actor, $member, $roles) {
            $target = DB::table('members')->where(['team_id' => $actor->team, 'id' => $member]);
            abort_unless($target->exists(), 404);
            if (!in_array('admin', $roles, true) && DB::table('member_roles')->where(['member_id' => $member, 'role_code' => 'admin'])->exists()) {
                abort_unless(DB::table('member_roles')->join('members', 'members.id', '=', 'member_roles.member_id')
                    ->where('team_id', $actor->team)->where('role_code', 'admin')->count() > 1, 422, 'В команде должен остаться администратор.');
            }
            if (!array_intersect($roles, ['employee', 'manager'])) {
                abort_if(DB::table('tasks')->where('assignee_id', $member)->exists()
                    || DB::table('timers')->where('member_id', $member)->whereNull('stopped_at')->exists(),
                    422, 'Перед отзывом рабочей роли передайте задачи и остановите таймер.');
            }
            DB::table('member_roles')->where('member_id', $member)->delete();
            DB::table('member_roles')->insert(array_map(fn ($code) => ['member_id' => $member, 'role_code' => $code], $roles));

            return ['role_codes' => $roles];
        });
    }

    public function invitations(Request $request)
    {
        $actor = Actor::from($request, 'admin');
        $perPage = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100'])['per_page'] ?? 50;
        $results = DB::table('invitations')->where('team_id', $actor->team)->orderByDesc('expires_at')
            ->paginate($perPage, ['id', 'email', 'accepted_at', 'expires_at']);
        $roles = DB::table('invitation_roles')->whereIn('invitation_id', $results->pluck('id'))->get()->groupBy('invitation_id');

        return $results->through(fn ($item) => [...(array) $item, 'role_codes' => $roles->get($item->id)->pluck('role_code')]);
    }

    public function invite(Request $request)
    {
        $actor = Actor::from($request, 'admin');
        $data = $request->validate(['email' => 'required|email|max:254', ...self::ROLES]);
        $email = mb_strtolower($data['email']);
        $result = Team::change($actor, null, function () use ($actor, $email, $data) {
            abort_if(DB::table('members')->join('users', 'members.user_id', '=', 'users.id')
                ->where('team_id', $actor->team)->where('email', $email)->exists(), 422, 'Адрес уже состоит в команде.');
            $pending = DB::table('invitations')->where(['team_id' => $actor->team, 'email' => $email])->whereNull('accepted_at');
            $old = $pending->first();
            abort_if($old && now()->lt($old->expires_at), 422, 'Приглашение для этого адреса уже действует.');
            if ($old) {
                $pending->delete();
            }
            $id = (string) Str::uuid();
            $token = Str::random(64);
            DB::table('invitations')->insert(['id' => $id, 'team_id' => $actor->team, 'email' => $email,
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(7)]);
            DB::table('invitation_roles')->insert(array_map(fn ($role) => ['invitation_id' => $id, 'role_code' => $role], $data['role_codes']));

            return ['id' => $id, 'email' => $email, 'token' => $token, 'role_codes' => $data['role_codes']];
        });

        return response()->json($result, 201);
    }

    public function accept(Request $request): array
    {
        $user = DB::table('users')->find($request->session()->get('user_id'));
        abort_unless($user, 401);
        $token = $request->validate(['token' => 'required|string|size:64'])['token'];
        $query = DB::table('invitations')->where('token_hash', hash('sha256', $token))->where('email', $user->email);
        $teamId = $query->value('team_id');
        abort_unless($teamId, 404);
        DB::transaction(function () use ($query, $user, $teamId) {
            $team = Team::whereKey($teamId)->lockForUpdate()->firstOrFail();
            $invitation = $query->whereNull('accepted_at')->first();
            if (!$invitation || now()->gte($invitation->expires_at)) {
                throw new ApiError(409, 'invalid_invitation', 'Срок приглашения истёк или оно уже принято.');
            }
            $id = (string) Str::uuid();
            DB::table('members')->insert(['id' => $id, 'team_id' => $teamId, 'user_id' => $user->id]);
            $roles = DB::table('invitation_roles')->where('invitation_id', $invitation->id)->pluck('role_code');
            DB::table('member_roles')->insert($roles->map(fn ($role) => ['member_id' => $id, 'role_code' => $role])->all());
            $query->update(['accepted_at' => now()]);
            $team->increment('plan_revision');
        });
        return app(SessionController::class)->open($request, $user->id, $teamId);
    }
}
