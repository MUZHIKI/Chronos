<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public static function deniedActions(): iterable
    {
        $other = Demo::OTHER_TASK;
        $foreign = self::FOREIGN_TASK;
        $teamMember = self::SECOND_MEMBER;
        $empty = 'd0000000-0000-4000-8000-000000000001';
        yield 'без сессии' => [null, 'GET', '/tasks', [], 401];
        yield 'сотрудник открывает чужую задачу' => [Demo::EMPLOYEE, 'GET', '/tasks/'.$other, [], 404];
        yield 'сотрудник правит чужую задачу' => [Demo::EMPLOYEE, 'PATCH', '/tasks/'.$other, ['expected_revision' => 0], 404];
        yield 'предпросмотр чужой задачи' => [Demo::EMPLOYEE, 'POST', '/plan/preview', ['task_id' => $other, 'expected_revision' => 0], 404];
        yield 'сотрудник указывает чужого исполнителя' => [Demo::EMPLOYEE, 'POST', '/plan/preview', ['task_id' => Demo::TASK,
            'assignee_id' => Demo::MANAGER, 'expected_revision' => 0], 403];
        yield 'сводка коллеги недоступна' => [Demo::EMPLOYEE, 'GET', '/capacity?member_id='.Demo::MANAGER, [], 403];
        yield 'сводка команды недоступна сотруднику' => [Demo::EMPLOYEE, 'GET', '/team/capacity', [], 403];
        yield 'у сотрудника нет выдачи ролей' => [Demo::EMPLOYEE, 'PATCH', '/members/'.Demo::MANAGER.'/roles',
            ['role_codes' => ['admin']], 403];
        yield 'сотрудник не создаёт приглашения' => [Demo::EMPLOYEE, 'POST', '/invitations', [], 403];
        yield 'оценка чужой задачи недоступна ИИ' => [Demo::EMPLOYEE, 'POST', '/ai/estimates',
            ['task_id' => $other, 'description' => 'Подсчитать работу'], 404];
        yield 'сотрудник не запрашивает изменение плана команды' => [Demo::EMPLOYEE, 'POST', '/ai/plans', [], 403];
        yield 'сотрудник не подтверждает рекомендацию' => [Demo::EMPLOYEE, 'POST', '/ai/proposals/'.$empty.'/confirm',
            ['expected_revision' => 0, 'confirmed' => true], 403];
        yield 'таймер чужой задачи недоступен' => [Demo::EMPLOYEE, 'POST', '/timers', ['task_id' => $other], 404];
        yield 'ручная запись для чужой задачи недоступна' => [Demo::EMPLOYEE, 'POST', '/time-entries',
            ['task_id' => $other, 'start_at' => '2026-12-01T10:00:00Z', 'end_at' => '2026-12-01T11:00:00Z'], 404];
        yield 'руководитель не читает задачу другой команды' => [Demo::MANAGER, 'GET', '/tasks/'.$foreign, [], 404];
        yield 'руководитель не читает график другой команды' => [Demo::MANAGER, 'GET', '/capacity?member_id='.$teamMember, [], 404];
        yield 'руководитель не добавляет другую команду в ИИ' => [Demo::MANAGER, 'POST', '/ai/estimates',
            ['task_id' => $foreign, 'description' => 'Другая команда'], 404];
        yield 'администратор не читает рабочие задачи' => [Demo::ADMIN, 'GET', '/tasks', [], 403];
        yield 'администратор не читает личный график' => [Demo::ADMIN, 'GET', '/me/schedule', [], 403];
        yield 'администратор не получает историю ИИ' => [Demo::ADMIN, 'POST', '/ai/estimates', ['description' => 'Оценка'], 403];
        yield 'администратор не правит роли другой команды' => [Demo::ADMIN, 'PATCH', '/members/'.$teamMember.'/roles',
            ['role_codes' => ['employee']], 404];
        yield 'руководитель не создаёт приглашения' => [Demo::MANAGER, 'POST', '/invitations', [], 403];
        yield 'руководитель не может остановить таймер коллеги' => [Demo::MANAGER, 'POST', '/timers/'.$empty.'/stop', [], 404];
    }

    #[DataProvider('deniedActions')]
    public function test_denied_requests_are_scoped_before_access(string|null $member, string $method, string $path, array $data, int $status): void
    {
        Http::fake();
        $this->addSecondTeam();
        if ($path === '/timers/d0000000-0000-4000-8000-000000000001/stop') {
            DB::table('timers')->insert(['id' => 'd0000000-0000-4000-8000-000000000001', 'team_id' => Demo::TEAM,
                'member_id' => Demo::EMPLOYEE, 'task_id' => Demo::TASK,
                'user_id' => DB::table('members')->where('id', Demo::EMPLOYEE)->value('user_id'), 'start_key' => 'other-actor', 'started_at' => now()]);
        }
        if ($member) {
            $this->asMember($member);
        }
        if (str_starts_with($path, '/capacity?')) {
            [$from, $to] = $this->week();
            $path .= '&from='.$from.'&to='.$to;
        }
        $this->json($method, self::API.$path, $data, ['Idempotency-Key' => 'permission-check'])
            ->assertStatus($status)->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
        Http::assertNothingSent();
    }

    public function test_filters_never_widen_employee_or_manager_scope(): void
    {
        $this->addSecondTeam();
        $this->asMember(Demo::EMPLOYEE)->getJson(self::API.'/tasks?assignee_id='.Demo::MANAGER.'&status_code=done')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asMember(Demo::EMPLOYEE)->getJson(self::API.'/tasks?assignee_id='.Demo::EMPLOYEE.'&priority_code=high')
            ->assertOk()->assertJsonPath('data.0.id', Demo::TASK);
        $this->asMember(Demo::MANAGER)->getJson(self::API.'/tasks?assignee_id='.self::SECOND_MEMBER)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asMember(Demo::MANAGER)->getJson(self::API.'/tasks?status_code=done')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', Demo::OTHER_TASK);
    }

    public function test_invitation_is_bound_to_email_and_creates_only_team_membership(): void
    {
        $this->addSecondTeam();
        $invite = $this->asMember(Demo::ADMIN)->postJson(self::API.'/invitations',
            ['email' => 'guest@chronos.test', 'role_codes' => ['employee', 'manager']])->assertCreated();
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/invitations/accept', ['token' => $invite->json('token')])->assertNotFound();
        $guest = 'f0000000-0000-4000-8000-000000000001';
        $hash = DB::table('users')->where('email', 'vladimir@chronos.test')->value('password');
        DB::table('users')->insert(['id' => $guest, 'name' => 'Гость', 'email' => 'guest@chronos.test', 'password' => $hash]);
        $this->withSession(['user_id' => $guest, 'team_id' => null])->postJson(self::API.'/invitations/accept',
            ['token' => $invite->json('token')])->assertOk()->assertJsonPath('team.id', Demo::TEAM)->assertJsonCount(2, 'role_codes');
        $this->postJson(self::API.'/invitations/accept', ['token' => $invite->json('token')])->assertConflict();
        $this->asMember(Demo::ADMIN)->getJson(self::API.'/invitations')->assertOk()->assertJsonMissingPath('data.0.token')
            ->assertJsonMissingPath('data.0.token_hash');
    }
}
