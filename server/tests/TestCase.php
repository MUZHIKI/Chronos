<?php

namespace Tests;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends LaravelTestCase
{
    protected const API = '/api/v1';
    protected const TEAM_TWO = 'a0000000-0000-4000-8000-000000000002';
    protected const SECOND_MEMBER = 'b0000000-0000-4000-8000-000000000009';
    protected const FOREIGN_TASK = 'c0000000-0000-4000-8000-000000000009';

    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.connections.pgsql');
        if (!$app->environment('testing') || $connection['url'] || !preg_match('/_tests?$/D', $connection['database'])) {
            throw new \RuntimeException('Для этих тестов задайте отдельную базу PostgreSQL с суффиксом _tests, без DB_URL.');
        }

        return $app;
    }

    protected function asMember(string $member, string $team = DatabaseSeeder::TEAM): static
    {
        return $this->withSession(['user_id' => DB::table('members')->where('id', $member)->value('user_id'), 'team_id' => $team]);
    }

    protected function week(): array
    {
        $date = now('Europe/Samara')->startOfWeek();

        return [$date->toDateString(), $date->copy()->addDays(6)->toDateString()];
    }

    protected function pathRange(string $path, string $from, string $to, array $extra = []): string
    {
        return self::API.$path.'?'.http_build_query(['from' => $from, 'to' => $to, ...$extra]);
    }

    protected function addSecondTeam(): void
    {
        $monday = $this->week()[0];
        $id = DB::table('members')->where('id', DatabaseSeeder::EMPLOYEE)->value('user_id');
        DB::table('teams')->insert(['id' => self::TEAM_TWO, 'name' => 'Другая команда', 'timezone' => 'Europe/Samara']);
        DB::table('members')->insert(['id' => self::SECOND_MEMBER, 'team_id' => self::TEAM_TWO, 'user_id' => $id]);
        DB::table('member_roles')->insert(['member_id' => self::SECOND_MEMBER, 'role_code' => 'manager']);
        DB::table('tasks')->insert(['id' => self::FOREIGN_TASK, 'team_id' => self::TEAM_TWO, 'assignee_id' => self::SECOND_MEMBER,
            'title' => 'Изолированный проект', 'description' => 'Контекст из второй команды', 'estimate_minutes' => 60,
            'due_date' => $monday, 'priority_code' => 'medium', 'status_code' => 'done']);
        DB::table('task_days')->insert(['task_id' => self::FOREIGN_TASK, 'date' => $monday, 'planned_minutes' => 60]);
    }
}
