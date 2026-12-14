# 01: Walking skeleton: schema → CLI import

**What to build:** One command brings the stack up, and one command loads a well-formed CSV end to end. `docker compose up` starts the database and the application with the schema applied; schema creation is safe to run repeatedly; importing a small clean file stores normalised enrolments.

Interface contract for the import command: `php bin/sync import --file <csv> [--dry-run] [--format=json|text]` and `php bin/sync create-schema`.

**Blocked by:** None (can start immediately)

**Status:** ready-for-agent

- [ ] `docker compose up` starts the database and application with the schema applied, with no manual step
- [ ] Schema creation run twice in a row succeeds and changes nothing the second time
- [ ] Importing a three-row clean file stores three enrolments, with emails trimmed and lowercased and timestamps stored in UTC
- [ ] An unrelated run of the import command cannot start before the schema exists (clear failure, not a stack trace)
- [ ] One integration test proves rows land in the table; no database mock anywhere
- [ ] Connection settings come only from the environment
