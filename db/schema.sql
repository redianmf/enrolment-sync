-- Schema for the enrolment sync tool.
-- Every statement is idempotent so that create-schema can run repeatedly.

CREATE TABLE IF NOT EXISTS enrolments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email text NOT NULL,
    first_name text NOT NULL,
    last_name text NOT NULL,
    course_code text NOT NULL,
    role text NOT NULL,
    status text NOT NULL,
    starts_at timestamptz NOT NULL,
    ends_at timestamptz NOT NULL,
    source_updated_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT enrolments_person_course_unique UNIQUE (email, course_code),
    CONSTRAINT enrolments_dates_ordered CHECK (ends_at >= starts_at),
    CONSTRAINT enrolments_role_valid CHECK (role IN ('student', 'teacher', 'assistant')),
    CONSTRAINT enrolments_status_valid CHECK (status IN ('active', 'suspended'))
);

CREATE INDEX IF NOT EXISTS enrolments_course_code_index ON enrolments (course_code);
