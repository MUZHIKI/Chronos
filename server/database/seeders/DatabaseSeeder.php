<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class DatabaseSeeder extends Seeder
{
    public const TEAM = 'a0000000-0000-4000-8000-000000000001';
    public const EMPLOYEE = 'b0000000-0000-4000-8000-000000000001';
    public const MANAGER = 'b0000000-0000-4000-8000-000000000002';
    public const ADMIN = 'b0000000-0000-4000-8000-000000000003';
    public const TASK = 'c0000000-0000-4000-8000-000000000001';
    public const OTHER_TASK = 'c0000000-0000-4000-8000-000000000002';

    public function run(): void
    {
        $password = config('chronos.demo_password');
        if (!app()->environment('local', 'testing') || !$password) {
            throw new \RuntimeException('Для учебных данных задайте CHRONOS_DEMO_PASSWORD в APP_ENV=local.');
        }
        if (DB::table('teams')->where('id', self::TEAM)->exists()) {
            return;
        }

        $week = CarbonImmutable::now('Europe/Samara')->startOfWeek();
        DB::transaction(function () use ($password, $week) {
            DB::table('teams')->insert(['id' => self::TEAM, 'name' => 'Команда Chronos', 'timezone' => 'Europe/Samara']);
            $hash = Hash::make($password, ['rounds' => max(12, (int) config('hashing.bcrypt.rounds'))]);
            $people = [
                self::EMPLOYEE => ['Владимир Душкин', 'vladimir', 'employee', [0, 1, 3, 4], 780],
                self::MANAGER => ['Эльмир Нуруллин', 'elmir', 'manager', [0, 1, 2, 3, 4], 1080],
                self::ADMIN => ['Администратор', 'admin', 'admin', [], 0],
            ];
            foreach ($people as $member => [$name, $login, $role, $days, $end]) {
                $user = (string) Str::uuid();
                DB::table('users')->insert(['id' => $user, 'name' => $name, 'email' => $login.'@chronos.test', 'password' => $hash]);
                DB::table('members')->insert(['id' => $member, 'team_id' => self::TEAM, 'user_id' => $user]);
                DB::table('member_roles')->insert(['member_id' => $member, 'role_code' => $role]);
                foreach ($days as $weekday) {
                    DB::table('weekly_intervals')->insert(['id' => (string) Str::uuid(), 'member_id' => $member,
                        'weekday' => $weekday, 'start_minute' => 540, 'end_minute' => $end]);
                }
            }

            $tasks = [
                self::TASK => [self::EMPLOYEE, 'Рабочая область', 'Реализовать формы и обработку данных рабочего экрана.',
                    'high', 'active', [0 => 300, 1 => 300, 3 => 300, 4 => 300]],
                self::OTHER_TASK => [self::MANAGER, 'Проверка навигации', 'Проверить переходы между графиком и задачами.',
                    'medium', 'done', [1 => 120]],
            ];
            foreach ($tasks as $id => [$owner, $title, $description, $priority, $status, $plan]) {
                DB::table('tasks')->insert(['id' => $id, 'team_id' => self::TEAM, 'assignee_id' => $owner, 'title' => $title,
                    'description' => $description, 'estimate_minutes' => array_sum($plan),
                    'due_date' => $week->addDays(4)->toDateString(), 'priority_code' => $priority, 'status_code' => $status]);
                foreach ($plan as $day => $minutes) {
                    DB::table('task_days')->insert(['task_id' => $id, 'date' => $week->addDays($day)->toDateString(), 'planned_minutes' => $minutes]);
                }
            }
            $start = $week->addDay()->setHour(11)->utc();
            DB::table('time_entries')->insert(['id' => (string) Str::uuid(), 'team_id' => self::TEAM,
                'member_id' => self::MANAGER, 'task_id' => self::OTHER_TASK, 'start_at' => $start, 'end_at' => $start->addHours(2)]);
        });
    }
}
