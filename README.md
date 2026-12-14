# Enrolment Sync

Loads student information system (SIS) enrolment exports into PostgreSQL through
one import core, shared by a web UI, a CLI and an HTTP API.

```
upload → parse → validate → diff preview → apply
```

The file is the source of truth: after an apply, the database matches the file,
except that stored data is never replaced by older data and rows that cannot be
trusted never change anything. Every row is classified as `create`, `update`,
`unchanged`, `skip` or `conflict`, each with a reason code.

## Requirements

- Docker with Compose

## Quick start

```sh
docker compose up -d --build
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv
```

This starts PostgreSQL, creates the schema, serves the API on
<http://localhost:8000/health>, and serves the web UI on
<http://localhost:5173>. The UI uploads a file, shows the preview — including
how many enrolments an apply would delete — and applies it only after that
review.

For the API alone:

```sh
curl -F file=@sample/enrolments_sample.csv http://localhost:8000/api/previews
```

## CLI

```sh
# Create or update the database schema (safe to run repeatedly)
docker compose run --rm api php bin/sync create-schema

# Import a file
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv

# Show what would happen without writing
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run
```

The API service mounts this repository at `/app`, so `php bin/sync` can also be
run inside a running container with `docker compose exec api ...`.

## Tests

```sh
make test        # PHP integration suite against a real PostgreSQL
make test-web    # typecheck, lint and component tests for the web UI
make e2e         # one Playwright browser flow (host Node + browser required)
```

The PHP suite runs against a real PostgreSQL instance — there are no database
mocks, because the behaviour under test includes SQL constraints and
transactions. The web tests mock only the HTTP client seam; the Playwright
flow runs against the real API and database.

To work on the UI with a host Node instead of the container:

```sh
npm --prefix web install
npm --prefix web run dev   # http://localhost:5173, proxies /api to :8000
```

## Configuration

Copy `.env.example` to `.env` to override defaults. The connection is read from
the environment; nothing is hard-coded.

| Variable | Default | Purpose |
| --- | --- | --- |
| `DB_HOST` | `db` | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | database name |
| `DB_USER` | `sync` | database user |
| `DB_PASSWORD` | `sync` | database password |
| `APP_TIMEZONE` | `Pacific/Auckland` | how offset-less source timestamps are read |
| `PREVIEW_TTL_MINUTES` | `30` | how long an uploaded preview stays available |
| `MAX_UPLOAD_BYTES` | `64000000` | ceiling for a preview upload, enforced on the file itself |

Timestamps are stored in UTC. Emails are stored lowercased, because email
identifies a person.

## Layout

- `bin/sync` — CLI entry point
- `src/Import` — the import core (framework-free)
- `src/Cli` — CLI adapter
- `src/Http` — HTTP API (Slim) over the same core
- `web/` — Vite + React + TypeScript client
- `db/schema.sql` — idempotent schema, applied by `create-schema`
- `fixtures/` — deliberately messy CSV fixtures used by the tests
- `.scratch/enrolment-sync/` — spec and tickets for the remaining work
