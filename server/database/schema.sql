CREATE TABLE users (
    id uuid PRIMARY KEY,
    name varchar(150) NOT NULL,
    email varchar(254) UNIQUE NOT NULL,
    password varchar(255) NOT NULL
);
CREATE TABLE teams (
    id uuid PRIMARY KEY,
    name varchar(150) NOT NULL,
    timezone varchar(80) NOT NULL,
    plan_revision bigint NOT NULL DEFAULT 0 CHECK (plan_revision >= 0)
);
CREATE TABLE roles (code varchar(20) PRIMARY KEY, label varchar(50) NOT NULL);
CREATE TABLE priority_levels (code varchar(20) PRIMARY KEY, label varchar(50) NOT NULL);
CREATE TABLE task_statuses (code varchar(20) PRIMARY KEY, label varchar(50) NOT NULL);
INSERT INTO roles VALUES ('employee', 'Сотрудник'), ('manager', 'Руководитель'), ('admin', 'Администратор');
INSERT INTO priority_levels VALUES ('low', 'Низкий'), ('medium', 'Средний'), ('high', 'Высокий');
INSERT INTO task_statuses VALUES ('planned', 'Запланирована'), ('active', 'В работе'), ('done', 'Завершена');

CREATE TABLE members (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    user_id uuid NOT NULL REFERENCES users (id),
    UNIQUE (team_id, user_id), UNIQUE (team_id, id)
);
CREATE INDEX members_user ON members (user_id);
CREATE TABLE member_roles (
    member_id uuid REFERENCES members (id) ON DELETE CASCADE,
    role_code varchar(20) REFERENCES roles (code),
    PRIMARY KEY (member_id, role_code)
);
CREATE TABLE invitations (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    email varchar(254) NOT NULL,
    token_hash char(64) UNIQUE NOT NULL,
    expires_at timestamptz NOT NULL,
    accepted_at timestamptz
);
CREATE UNIQUE INDEX invitations_pending ON invitations (team_id, email) WHERE accepted_at IS NULL;
CREATE TABLE invitation_roles (
    invitation_id uuid REFERENCES invitations (id) ON DELETE CASCADE,
    role_code varchar(20) REFERENCES roles (code),
    PRIMARY KEY (invitation_id, role_code)
);
CREATE TABLE weekly_intervals (
    id uuid PRIMARY KEY,
    member_id uuid NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    weekday smallint NOT NULL CHECK (weekday BETWEEN 0 AND 6),
    start_minute smallint NOT NULL,
    end_minute smallint NOT NULL,
    CHECK (start_minute >= 0 AND end_minute <= 1440 AND start_minute < end_minute
        AND start_minute % 15 = 0 AND end_minute % 15 = 0),
    UNIQUE (member_id, weekday, start_minute)
);
CREATE TABLE tasks (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    assignee_id uuid NOT NULL,
    title varchar(150) NOT NULL,
    description text NOT NULL,
    estimate_minutes integer NOT NULL CHECK (estimate_minutes > 0 AND estimate_minutes % 15 = 0),
    due_date date NOT NULL,
    priority_code varchar(20) NOT NULL REFERENCES priority_levels (code),
    status_code varchar(20) NOT NULL REFERENCES task_statuses (code),
    UNIQUE (team_id, id),
    FOREIGN KEY (team_id, assignee_id) REFERENCES members (team_id, id)
);
CREATE INDEX tasks_team_assignee ON tasks (team_id, assignee_id);
CREATE TABLE task_days (
    task_id uuid REFERENCES tasks (id) ON DELETE CASCADE,
    date date NOT NULL,
    planned_minutes integer NOT NULL CHECK (planned_minutes >= 0 AND planned_minutes % 15 = 0),
    PRIMARY KEY (task_id, date)
);
CREATE TABLE date_changes (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    member_id uuid NOT NULL,
    task_id uuid,
    date date NOT NULL,
    kind varchar(10) NOT NULL CHECK (kind IN ('extra', 'absence')),
    full_day boolean NOT NULL,
    start_minute smallint,
    end_minute smallint,
    FOREIGN KEY (team_id, member_id) REFERENCES members (team_id, id),
    FOREIGN KEY (team_id, task_id) REFERENCES tasks (team_id, id),
    CHECK ((full_day AND kind = 'absence' AND start_minute IS NULL AND end_minute IS NULL)
        OR (NOT full_day AND start_minute IS NOT NULL AND end_minute IS NOT NULL
            AND start_minute >= 0 AND end_minute <= 1440 AND start_minute < end_minute
            AND start_minute % 15 = 0 AND end_minute % 15 = 0))
);
CREATE INDEX date_changes_member_date ON date_changes (member_id, date);
CREATE TABLE timers (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    member_id uuid NOT NULL,
    task_id uuid NOT NULL,
    start_key varchar(160) NOT NULL,
    started_at timestamptz NOT NULL,
    stopped_at timestamptz,
    CHECK (stopped_at >= started_at),
    UNIQUE (member_id, start_key), UNIQUE (team_id, member_id, task_id, id),
    FOREIGN KEY (team_id, member_id) REFERENCES members (team_id, id),
    FOREIGN KEY (team_id, task_id) REFERENCES tasks (team_id, id)
);
CREATE UNIQUE INDEX timers_one_active_member ON timers (member_id) WHERE stopped_at IS NULL;
CREATE TABLE time_entries (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    member_id uuid NOT NULL,
    task_id uuid NOT NULL,
    timer_id uuid UNIQUE,
    start_at timestamptz NOT NULL,
    end_at timestamptz NOT NULL,
    duration_seconds integer GENERATED ALWAYS AS (floor(extract(epoch FROM end_at - start_at))) STORED,
    CHECK (end_at > start_at OR (timer_id IS NOT NULL AND end_at = start_at)),
    FOREIGN KEY (team_id, member_id) REFERENCES members (team_id, id),
    FOREIGN KEY (team_id, task_id) REFERENCES tasks (team_id, id),
    FOREIGN KEY (team_id, member_id, task_id, timer_id) REFERENCES timers (team_id, member_id, task_id, id)
);
CREATE INDEX time_entries_task ON time_entries (task_id);
CREATE INDEX time_entries_member_start ON time_entries (member_id, start_at);
CREATE TABLE plan_proposals (
    id uuid PRIMARY KEY,
    team_id uuid NOT NULL REFERENCES teams (id),
    member_id uuid NOT NULL,
    task_id uuid NOT NULL,
    kind varchar(10) NOT NULL CHECK (kind IN ('move', 'reassign')),
    base_revision bigint NOT NULL,
    expires_at timestamptz NOT NULL,
    patch jsonb NOT NULL,
    explanation text NOT NULL,
    FOREIGN KEY (team_id, member_id) REFERENCES members (team_id, id),
    FOREIGN KEY (team_id, task_id) REFERENCES tasks (team_id, id)
);
CREATE TABLE sessions (
    id varchar(255) PRIMARY KEY,
    user_id uuid REFERENCES users (id),
    ip_address varchar(45),
    user_agent text,
    payload text NOT NULL,
    last_activity integer NOT NULL
);
CREATE INDEX sessions_last_activity ON sessions (last_activity);
CREATE TABLE login_attempts (
    identifier char(64) PRIMARY KEY,
    failures integer NOT NULL DEFAULT 0,
    locked_until timestamptz
);
