<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(file_get_contents(__DIR__.'/../schema.sql'));
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE plan_proposals, time_entries, timers, date_changes, task_days, tasks,
            weekly_intervals, invitation_roles, invitations, member_roles, members, task_statuses,
            priority_levels, roles, login_attempts, sessions, teams, users');
    }
};
