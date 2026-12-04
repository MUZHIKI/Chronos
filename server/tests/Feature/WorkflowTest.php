<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_credentials_select_a_membership_and_five_failures_lock_it_for_fifteen_minutes(): void
    {
        $email = 'vladimir@chronos.test';
        $stored = DB::table('users')->where('email', $email)->value('password');
        self::assertSame('bcrypt', password_get_info($stored)['algoName']);
        self::assertGreaterThanOrEqual(12, password_get_info($stored)['options']['cost']);
        self::assertTrue(password_verify('chronos-tests', $stored));
        $this->freezeSecond();
        for ($i = 1; $i <= 5; $i++) {
            $wrong = $this->postJson(self::API.'/session', ['email' => $email, 'password' => 'wrong']);
            $wrong->assertStatus($i === 5 ? 429 : 401)->assertJsonPath('error.code', $i === 5 ? 'locked' : 'invalid_credentials');
        }
        $this->postJson(self::API.'/session', ['email' => $email, 'password' => 'chronos-tests'])
            ->assertStatus(429)->assertHeader('Retry-After', '900');
        $this->travel(14)->minutes();
        $this->postJson(self::API.'/session', ['email' => $email, 'password' => 'chronos-tests'])
            ->assertStatus(429)->assertHeader('Retry-After', '60');
        $this->travel(1)->minutes();
        $login = $this->postJson(self::API.'/session', ['email' => $email, 'password' => 'chronos-tests']);
        $login->assertOk()->assertJsonPath('member_id', Demo::EMPLOYEE)->assertJsonPath('role_codes', ['employee']);
        $login->assertSessionHas('team_id', Demo::TEAM)->assertCookie(config('session.cookie'));
        $this->deleteJson(self::API.'/session')->assertNoContent()->assertSessionMissing('user_id');
    }

    public function test_roles_belong_to_the_selected_team(): void
    {
        $this->addSecondTeam();
        $this->postJson(self::API.'/session', ['email' => 'vladimir@chronos.test', 'password' => 'chronos-tests',
            'team_id' => self::TEAM_TWO])->assertOk()->assertJsonPath('member_id', self::SECOND_MEMBER)
            ->assertJsonPath('role_codes', ['manager'])->assertJsonCount(2, 'teams');
        $this->asMember(self::SECOND_MEMBER, self::TEAM_TWO)->patchJson(self::API.'/session', ['team_id' => Demo::TEAM])
            ->assertOk()->assertJsonPath('role_codes', ['employee']);
    }

    public function test_week_counts_specific_wednesday_and_recalculates_after_delete(): void
    {
        [$from, $to] = $this->week();
        $wednesday = now('Europe/Samara')->startOfWeek()->addDays(2)->toDateString();
        $this->asMember(Demo::EMPLOYEE);
        $path = $this->pathRange('/capacity', $from, $to);
        $this->getJson($path)->assertOk()->assertJsonPath('total.available_minutes', 960)
            ->assertJsonPath('total.planned_minutes', 1200)->assertJsonPath('total.deficit_minutes', 240);
        $change = ['date' => $wednesday, 'kind' => 'extra', 'full_day' => false,
            'start_minute' => 540, 'end_minute' => 720, 'task_id' => Demo::TASK];
        $this->postJson(self::API.'/me/schedule/preview', ['operation' => 'create', 'change' => $change,
            'from' => $from, 'to' => $to, 'expected_revision' => 0])->assertOk()
            ->assertJsonPath('before.total.deficit_minutes', 240)->assertJsonPath('after.total.deficit_minutes', 60);
        $this->assertDatabaseCount('date_changes', 0);
        $start = hrtime(true);
        $created = $this->postJson(self::API.'/me/date-changes', [...$change, 'expected_revision' => 0]);
        $created->assertCreated()->assertJsonPath('revision', 1)->assertJsonPath('change.task_id', Demo::TASK);
        $this->getJson($path)->assertOk()->assertJsonPath('total.available_minutes', 1140)
            ->assertJsonPath('total.deficit_minutes', 60)->assertJsonPath('days.2.intervals', [[540, 720]])
            ->assertJsonPath('total.daily_deficit_minutes', 240);
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        $next = now('Europe/Samara')->startOfWeek()->addWeek();
        $this->getJson($this->pathRange('/capacity', $next->toDateString(), $next->copy()->addDays(6)->toDateString()))
            ->assertOk()->assertJsonPath('total.available_minutes', 960)->assertJsonPath('days.2.available_minutes', 0);
        $this->deleteJson(self::API.'/me/date-changes/'.$created->json('change.id'), ['expected_revision' => 1])
            ->assertOk()->assertJsonPath('capacity.total.available_minutes', 960)->assertJsonPath('revision', 2);
    }

    public function test_schedule_edits_validate_overlaps_and_keep_exception_history(): void
    {
        [$from, $to] = $this->week();
        $this->asMember(Demo::EMPLOYEE);
        $interval = ['weekday' => 0, 'start_minute' => 540, 'end_minute' => 780];
        $overlap = [...$interval, 'start_minute' => 675];
        $this->putJson(self::API.'/me/schedule', ['intervals' => [$interval, $overlap], 'expected_revision' => 0])
            ->assertUnprocessable();
        $this->putJson(self::API.'/me/schedule', ['intervals' => [$interval, ['weekday' => 1, 'start_minute' => 540,
            'end_minute' => 780]], 'expected_revision' => 0])->assertOk()->assertJsonPath('revision', 1);
        $this->postJson(self::API.'/me/date-changes', ['date' => $from, 'kind' => 'extra', 'full_day' => false,
            'start_minute' => 600, 'end_minute' => 840, 'expected_revision' => 1])->assertUnprocessable();
        $absence = $this->postJson(self::API.'/me/date-changes', ['date' => $from, 'kind' => 'absence', 'full_day' => false,
            'start_minute' => 480, 'end_minute' => 600, 'expected_revision' => 1, 'task_id' => Demo::TASK]);
        $absence->assertCreated();
        $this->postJson(self::API.'/me/date-changes', ['date' => $from, 'kind' => 'absence', 'full_day' => false,
            'start_minute' => 570, 'end_minute' => 660, 'expected_revision' => 2])->assertCreated();
        $path = $this->pathRange('/capacity', $from, $to);
        $this->getJson($path)->assertOk()->assertJsonPath('days.0.available_minutes', 120);
        $this->patchJson(self::API.'/me/date-changes/'.$absence->json('change.id'), ['full_day' => true, 'expected_revision' => 3])
            ->assertOk()->assertJsonPath('change.start_minute', null)->assertJsonPath('change.task_id', Demo::TASK);
        $this->getJson($path)->assertOk()->assertJsonPath('days.0.available_minutes', 0)->assertJsonPath('days.0.tone', 'red');
        $this->deleteJson(self::API.'/me/date-changes/'.$absence->json('change.id'), ['expected_revision' => 4])
            ->assertOk()->assertJsonPath('capacity.days.0.available_minutes', 150);
        $this->assertDatabaseHas('tasks', ['id' => Demo::TASK, 'estimate_minutes' => 1200]);
    }

    public function test_task_validation_preview_and_reassignment_update_both_workers(): void
    {
        [$from, $to] = $this->week();
        $this->asMember(Demo::MANAGER);
        $fields = ['title' => 'Оценка', 'description' => 'Проверить задачу', 'estimate_minutes' => 90,
            'assignee_id' => Demo::EMPLOYEE, 'due_date' => $from, 'priority_code' => 'low', 'status_code' => 'active',
            'days' => [['date' => $from, 'planned_minutes' => 60]], 'expected_revision' => 0];
        $this->postJson(self::API.'/tasks', $fields)->assertUnprocessable();
        $this->postJson(self::API.'/tasks', [...$fields, 'estimate_minutes' => 60,
            'days' => [['date' => $to, 'planned_minutes' => 60]]])->assertUnprocessable();
        $fields['estimate_minutes'] = 60;
        $preview = $this->postJson(self::API.'/plan/preview', [...$fields, 'from' => $from]);
        $preview->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('deadline.before.remaining_minutes', -60)
            ->assertJsonPath('deadline.after.remaining_minutes', -120)->assertJsonPath('warnings.0.code', 'daily_deficit');
        $saved = $this->postJson(self::API.'/tasks', $fields);
        $saved->assertCreated()->assertJsonPath('task.estimate_minutes', 60)->assertJsonPath('revision', 1);
        $id = $saved->json('task.id');
        $this->postJson(self::API.'/plan/preview', ['task_id' => $id, 'title' => 'Только название', 'expected_revision' => 1])
            ->assertOk()->assertJsonCount(0, 'affected');
        $before = $this->getJson($this->pathRange('/team/capacity', $from, $to))->assertOk()->json('members');
        $this->patchJson(self::API.'/tasks/'.$id, ['assignee_id' => Demo::MANAGER, 'expected_revision' => 0])
            ->assertConflict()->assertJsonPath('error.code', 'stale_plan');
        $this->patchJson(self::API.'/tasks/'.$id, ['assignee_id' => Demo::MANAGER, 'expected_revision' => 1])
            ->assertOk()->assertJsonCount(2, 'affected')->assertJsonPath('task.assignee_id', Demo::MANAGER);
        $after = $this->getJson($this->pathRange('/team/capacity', $from, $to))->assertOk()->json('members');
        $before = collect($before)->keyBy('member_id');
        $after = collect($after)->keyBy('member_id');
        self::assertSame($before[Demo::EMPLOYEE]['total']['planned_minutes'] - 60, $after[Demo::EMPLOYEE]['total']['planned_minutes']);
        self::assertSame($before[Demo::MANAGER]['total']['planned_minutes'] + 60, $after[Demo::MANAGER]['total']['planned_minutes']);
    }

    public function test_date_change_task_link_survives_reassignment(): void
    {
        [$from] = $this->week();
        $change = $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/me/date-changes', ['date' => $from, 'kind' => 'absence',
            'full_day' => false, 'start_minute' => 540, 'end_minute' => 600, 'task_id' => Demo::TASK, 'expected_revision' => 0]);
        $change->assertCreated();
        $this->asMember(Demo::MANAGER)->patchJson(self::API.'/tasks/'.Demo::TASK, ['assignee_id' => Demo::MANAGER,
            'expected_revision' => 1])->assertOk();
        $path = self::API.'/me/date-changes/'.$change->json('change.id');
        $this->asMember(Demo::EMPLOYEE)->patchJson($path, ['end_minute' => 630, 'expected_revision' => 2])
            ->assertOk()->assertJsonPath('change.task_id', Demo::TASK);
        $this->patchJson($path, ['task_id' => null, 'expected_revision' => 3])->assertOk()->assertJsonPath('change.task_id', null);
        $this->patchJson($path, ['task_id' => Demo::TASK, 'expected_revision' => 4])->assertUnprocessable();
    }

    public function test_switching_team_does_not_allow_a_second_active_timer_for_one_user(): void
    {
        $this->addSecondTeam();
        $first = $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/timers', ['task_id' => Demo::TASK],
            ['Idempotency-Key' => 'start-team-one'])->assertCreated();
        $this->asMember(self::SECOND_MEMBER, self::TEAM_TWO)->getJson(self::API.'/timers/active')->assertOk()->assertJsonPath('timer', null);
        $this->postJson(self::API.'/timers', ['task_id' => self::FOREIGN_TASK], ['Idempotency-Key' => 'start-team-two'])
            ->assertConflict()->assertJsonPath('error.code', 'active_timer');
        $this->postJson(self::API.'/timers/'.$first->json('id').'/stop', [], ['Idempotency-Key' => 'stop-foreign'])
            ->assertNotFound();
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/timers/'.$first->json('id').'/stop', [], ['Idempotency-Key' => 'stop-own'])
            ->assertOk();
        $this->asMember(self::SECOND_MEMBER, self::TEAM_TWO)->postJson(self::API.'/timers', ['task_id' => self::FOREIGN_TASK],
            ['Idempotency-Key' => 'start-team-two'])->assertCreated();
    }

    public function test_timer_idempotency_fact_precision_and_manual_entries(): void
    {
        [$monday] = $this->week();
        $this->asMember(Demo::EMPLOYEE);
        $this->freezeSecond();
        $headers = ['Idempotency-Key' => 'start-a'];
        $started = $this->postJson(self::API.'/timers', ['task_id' => Demo::TASK], $headers);
        $started->assertCreated()->assertJsonPath('member_id', Demo::EMPLOYEE)->assertJsonPath('task_id', Demo::TASK);
        $this->postJson(self::API.'/timers', ['task_id' => Demo::TASK], $headers)->assertCreated()->assertExactJson($started->json());
        $this->postJson(self::API.'/timers', ['task_id' => Demo::TASK], ['Idempotency-Key' => 'start-b'])
            ->assertConflict()->assertJsonPath('error.code', 'active_timer');
        $this->travel(37)->seconds();
        $endpoint = self::API.'/timers/'.$started->json('id').'/stop';
        $stopped = $this->postJson($endpoint, [], ['Idempotency-Key' => 'stop-a']);
        $stopped->assertOk()->assertJsonPath('duration_seconds', 37)->assertJsonPath('timer_id', $started->json('id'));
        $this->postJson($endpoint, [], ['Idempotency-Key' => 'stop-b'])->assertOk()->assertExactJson($stopped->json());
        $this->assertDatabaseCount('timers', 1);
        $this->assertDatabaseHas('time_entries', ['id' => $stopped->json('id'), 'timer_id' => $started->json('id')]);
        $this->assertSame(1, DB::table('time_entries')->where('timer_id', $started->json('id'))->count());
        $manual = $this->postJson(self::API.'/time-entries', ['task_id' => Demo::TASK, 'start_at' => $monday.'T09:00:00+04:00',
            'end_at' => $monday.'T10:00:00+04:00']);
        $manual->assertCreated()->assertJsonPath('duration_seconds', 3600);
        $this->patchJson(self::API.'/time-entries/'.$manual->json('id'), ['end_at' => $monday.'T10:30:00+04:00'])
            ->assertOk()->assertJsonPath('duration_seconds', 5400);
        $this->getJson(self::API.'/tasks/'.Demo::TASK)->assertOk()->assertJsonPath('actual_hours', 1.51)
            ->assertJsonPath('estimate_minutes', 1200)->assertJsonPath('deviation_hours', -18.49)
            ->assertJsonPath('deviation_percent', -92.45);
        $this->deleteJson(self::API.'/time-entries/'.$manual->json('id'))->assertNoContent();
        $this->getJson(self::API.'/tasks/'.Demo::TASK)->assertOk()->assertJsonPath('actual_seconds', 37);
    }
}
