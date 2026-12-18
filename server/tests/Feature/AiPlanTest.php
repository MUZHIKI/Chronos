<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AiPlanTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['chronos.ai_url' => 'https://model.example/chat/completions',
            'chronos.ai_model' => 'model-test', 'chronos.ai_token' => 'server-token']);
        Http::preventStrayRequests();
    }

    private function reply(array $result): void
    {
        Http::fake(['model.example/*' => Http::response(['choices' => [['message' => ['content' =>
            json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]]]])]);
    }

    public function test_estimate_sends_only_allowed_history_and_redacts_description(): void
    {
        $this->addSecondTeam();
        $this->reply(['min_minutes' => 60, 'max_minutes' => 90, 'explanation' => 'Понадобится проверка переходов.']);
        $description = 'Проверить переходы. client@example.test, пароль=sample-secret';
        $this->asMember(Demo::MANAGER)->postJson(self::API.'/ai/estimates', ['description' => $description])
            ->assertOk()->assertJsonPath('history_used', true)->assertJsonPath('min_minutes', 60);
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/ai/estimates', ['description' => $description])
            ->assertOk()->assertJsonPath('history_used', false);
        $contexts = Http::recorded()->map(fn ($pair) => json_decode($pair[0]['messages'][1]['content'], true, 16, JSON_THROW_ON_ERROR));
        self::assertSame([['estimate_minutes' => 120, 'actual_minutes' => 120]], $contexts[0]['completed_tasks']);
        self::assertSame([], $contexts[1]['completed_tasks']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer server-token'));
        foreach ($contexts as $context) {
            self::assertStringNotContainsString('example.test', $context['description']);
            self::assertStringNotContainsString('sample-secret', $context['description']);
            self::assertSame(['description', 'completed_tasks'], array_keys($context));
        }
    }

    public function test_unsupported_provider_returns_error_without_changing_tasks(): void
    {
        $this->reply(['min_minutes' => 'час', 'max_minutes' => 120, 'explanation' => 'Некорректный диапазон.']);
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/ai/estimates', ['description' => 'Проверить форму'])
            ->assertStatus(503)->assertJsonPath('error.code', 'ai_unavailable');
        $this->assertDatabaseHas('tasks', ['id' => Demo::TASK, 'estimate_minutes' => 1200]);
        $this->assertDatabaseHas('teams', ['id' => Demo::TEAM, 'plan_revision' => 0]);
    }

    public function test_http_timeout_keeps_current_plan_available(): void
    {
        Http::fake(['model.example/*' => fn () => throw new ConnectionException('Operation timed out')]);
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/ai/estimates', ['description' => 'Проверить форму'])
            ->assertStatus(504)->assertJsonPath('error.code', 'ai_timeout');
        $this->getJson(self::API.'/tasks/'.Demo::TASK)->assertOk()->assertJsonPath('estimate_minutes', 1200);
        $this->assertDatabaseHas('teams', ['id' => Demo::TEAM, 'plan_revision' => 0]);
    }

    public function test_transfer_with_same_weekly_total_is_blocked_by_worse_daily_deficit(): void
    {
        $monday = now('Europe/Samara')->startOfWeek();
        $tuesday = $monday->copy()->addDay()->toDateString();
        $monday = $monday->toDateString();
        $task = 'c0000000-0000-4000-8000-000000000003';
        DB::table('task_days')->where('task_id', Demo::TASK)->where('date', $monday)->update(['planned_minutes' => 240]);
        DB::table('tasks')->where('id', Demo::TASK)->update(['estimate_minutes' => 1140]);
        DB::table('tasks')->insert(['id' => $task, 'team_id' => Demo::TEAM, 'assignee_id' => Demo::EMPLOYEE,
            'title' => 'Малая правка', 'description' => 'Правка формы', 'estimate_minutes' => 60,
            'due_date' => $tuesday, 'priority_code' => 'low', 'status_code' => 'planned']);
        DB::table('task_days')->insert(['task_id' => $task, 'date' => $monday, 'planned_minutes' => 60]);
        $this->reply(['kind' => 'move', 'target_date' => $tuesday, 'explanation' => 'Попробовать вторник.']);
        $proposal = $this->asMember(Demo::MANAGER)->postJson(self::API.'/ai/plans', ['task_id' => $task,
            'date' => $monday, 'expected_revision' => 0, 'kind' => 'move']);
        $proposal->assertCreated()->assertJsonPath('validation.allowed', false);
        $target = collect($proposal->json('validation.affected'))->firstWhere('date', $tuesday);
        self::assertSame(60, $target['before']['deficit_minutes']);
        self::assertSame(120, $target['after']['deficit_minutes']);
        $this->postJson(self::API.'/ai/proposals/'.$proposal->json('id').'/confirm', ['confirmed' => true, 'expected_revision' => 0])
            ->assertUnprocessable()->assertJsonPath('error.code', 'growing_deficit');
        $this->assertDatabaseHas('task_days', ['task_id' => $task, 'date' => $monday, 'planned_minutes' => 60]);

        $patch = $proposal->json('patch');
        $this->postJson(self::API.'/plan/preview', [...$patch, 'task_id' => $task, 'expected_revision' => 0])
            ->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('warnings.0.code', 'daily_deficit');
        $this->patchJson(self::API.'/tasks/'.$task, [...$patch, 'expected_revision' => 0])
            ->assertOk()->assertJsonPath('revision', 1);
        $this->assertDatabaseHas('task_days', ['task_id' => $task, 'date' => $tuesday, 'planned_minutes' => 60]);
    }

    public function test_confirmation_rechecks_version_after_schedule_edit_and_allows_fresh_proposal(): void
    {
        [$date] = $this->week();
        $this->reply(['kind' => 'reassign', 'candidate' => 0, 'explanation' => 'У коллеги есть свободное время.']);
        $proposal = $this->asMember(Demo::MANAGER)->postJson(self::API.'/ai/plans',
            ['task_id' => Demo::TASK, 'date' => $date, 'expected_revision' => 0, 'kind' => 'reassign']);
        $proposal->assertCreated()->assertJsonPath('validation.allowed', true)->assertJsonPath('patch.assignee_id', Demo::MANAGER);
        $this->asMember(Demo::EMPLOYEE)->postJson(self::API.'/me/date-changes', ['date' => $date, 'kind' => 'absence',
            'full_day' => true, 'expected_revision' => 0])->assertCreated();
        $this->asMember(Demo::MANAGER)->postJson(self::API.'/ai/proposals/'.$proposal->json('id').'/confirm',
            ['confirmed' => true, 'expected_revision' => 0])->assertConflict()->assertJsonPath('error.code', 'stale_plan');
        $this->assertDatabaseHas('tasks', ['id' => Demo::TASK, 'assignee_id' => Demo::EMPLOYEE]);
        $fresh = $this->postJson(self::API.'/ai/plans', [
            'task_id' => Demo::TASK, 'date' => $date, 'expected_revision' => 1, 'kind' => 'reassign',
        ])->assertCreated()->assertJsonPath('validation.allowed', true);
        $this->postJson(self::API.'/ai/proposals/'.$fresh->json('id').'/confirm', ['confirmed' => true, 'expected_revision' => 1])
            ->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('task.assignee_id', Demo::MANAGER);
        $this->assertDatabaseHas('tasks', ['id' => Demo::TASK, 'estimate_minutes' => 1200]);
        [$from, $to] = $this->week();
        $capacity = $this->getJson($this->pathRange('/team/capacity', $from, $to))->assertOk()->json('members');
        $byMember = collect($capacity)->keyBy('member_id');
        self::assertSame(0, $byMember[Demo::EMPLOYEE]['total']['planned_minutes']);
        self::assertSame(1320, $byMember[Demo::MANAGER]['total']['planned_minutes']);
        self::assertSame('green', $byMember[Demo::MANAGER]['total']['tone']);
    }
}
