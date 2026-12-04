<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared('
            ALTER TABLE members ADD CONSTRAINT members_id_user_unique UNIQUE (id, user_id);
            ALTER TABLE timers ADD COLUMN user_id uuid;
            UPDATE timers SET user_id = members.user_id FROM members WHERE members.id = timers.member_id;
            ALTER TABLE timers ALTER COLUMN user_id SET NOT NULL;
            ALTER TABLE timers ADD CONSTRAINT timers_member_user_fk
                FOREIGN KEY (member_id, user_id) REFERENCES members (id, user_id);
            CREATE UNIQUE INDEX timers_one_active_user ON timers (user_id) WHERE stopped_at IS NULL;
        ');
    }

    public function down(): void
    {
        DB::unprepared('
            DROP INDEX timers_one_active_user;
            ALTER TABLE timers DROP COLUMN user_id;
            ALTER TABLE members DROP CONSTRAINT members_id_user_unique;
        ');
    }
};
