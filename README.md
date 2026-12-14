# Enrolment Sync

Loads student information system (SIS) enrolment exports into PostgreSQL
through one import core, shared by a web UI, a CLI and an HTTP API, plus an
MCP server over stdio for agent callers.

```
upload → parse → validate → diff preview → apply
```

The file is the source of truth: after an apply, the database matches the
file, except that stored data is never replaced by older data and rows that
cannot be trusted never change anything. Every row is classified as
`create`, `update`, `unchanged`, `skip` or `conflict`, each with a reason
code (`ok`, `invalid_email`, `missing_field`, `bad_date`,
`ends_before_start`, `role_conflict_in_file`, `stale_source`,
`duplicate_in_file`). Previews classify without writing; applies recompute
the classification inside one locked transaction. See
[DECISIONS.md](./DECISIONS.md) for every ambiguity this resolves and why.

## Requirements

- Docker with Compose (everything else runs in containers)
- For the host-run web tests / browser flow only: Node 22+ and `make`
  (optional — direct commands are given below)

## Quick start (clean clone)

```sh
docker compose up -d --build
```

The first build installs PHP and Node dependencies into named volumes and
may take a few minutes. This starts PostgreSQL, creates the schema
(`migrate` runs `create-schema`), serves the API on
<http://localhost:8000/health>, and serves the web UI on
<http://localhost:5173>.

Verify from the CLI — dry run first (writes nothing), then a real import,
then the same import again (the second run must report everything
`unchanged` and write nothing):

```sh
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv
```

## Web UI

Open <http://localhost:5173>, upload `sample/enrolments_sample.csv` (or any
export in the format described under [Input CSV](#input-csv)), and review
the preview before applying:

- a summary card per action, **including how many stored enrolments an
  apply would delete** (the file is the source of truth, so enrolments the
  file does not name are removed — the count is shown *before* Apply);
- every classified row, filterable by action and by reason, and searchable
  by email or course code, with a plain-language explanation per row
  (stale rows show the stored timestamp they lost to);
- file-level errors (oversized, non-CSV, non-UTF-8, malformed header)
  reported in place, with an upload progress bar;
- after applying, the created/updated/deleted/rejected counts and a
  rejects-CSV download link that states when it expires.

## CLI

```sh
# Create or update the database schema (safe to run repeatedly)
docker compose run --rm api php bin/sync create-schema

# Import a file (text report)
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv

# Show what would happen without writing
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run

# Machine-readable report: exactly one compact JSON line on stdout
docker compose run --rm api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

- `--format=json` prints only `{"rows":[{"line":1,"action":"create","reason":"ok"}, …]}`:
  one entry per data row (1-based, header excluded, blank records skipped),
  with no other keys. Diagnostics go to stderr.
- `--format=text` (the default) prints read/skipped/created/updated/
  unchanged/deleted/rejected counts with per-line detail for rejected,
  skipped and conflicted rows, plus accepted-with-warning rows (e.g. a
  missing last name).
- Exit codes: `0` completed (rejections are data, not failure), `1` file or
  database error, `2` invalid arguments (usage on stderr). No stack traces.

The API service mounts this repository at `/app`, so inside a running
container `php bin/sync` also works via `docker compose exec api …`.

## HTTP API

Base URL in Compose: `http://localhost:8000`. The web UI calls the same
endpoints through its `/api` proxy.

| Endpoint | What it does |
| --- | --- |
| `POST /api/previews` | Multipart upload (`file` field, must be `.csv`). `201` with `{preview_id, filename, summary, expires_at}`. Classifies only — writes nothing to the database. |
| `GET /api/previews/{id}/rows` | Paged classified rows. Query: `action` (`create\|update\|unchanged\|skip\|conflict`), `reason` (any reason code), `q` (case-insensitive substring of email or course code), `page` (default 1), `per_page` (default 100, max 500). |
| `GET /api/previews/{id}/rejects.csv` | Only `skip`/`conflict` rows, as `line,reason,detail` plus the file's original columns under their original header names. |
| `POST /api/previews/{id}/apply` | Recomputes under the import lock and applies. `200` with `{preview_id, summary, written}`. Refuses with `410` if the preview is gone/expired, `409` if the stored upload no longer matches the previewed file. |
| `GET /health` | `{"status":"ok"}` (200), or `{"status":"unavailable"}` (503) when the database is unreachable. |

Full flow with curl:

```sh
PREVIEW_ID=$(curl -s -F file=@sample/enrolments_sample.csv http://localhost:8000/api/previews \
  | sed -E 's/.*"preview_id":"([^"]+)".*/\1/')

curl -s "http://localhost:8000/api/previews/$PREVIEW_ID/rows?action=conflict&per_page=5"
curl -s -o rejects.csv "http://localhost:8000/api/previews/$PREVIEW_ID/rejects.csv"
curl -s -X POST "http://localhost:8000/api/previews/$PREVIEW_ID/apply"
```

A `summary` counts every action (`actions.skip` includes validation
rejects, duplicates and stale rows; `rejected` counts validation rejects
alone; `warnings` counts accepted rows with a partial name; `deleted`
counts stored enrolments an apply would remove):

```json
{"rows":36,"actions":{"create":33,"update":0,"unchanged":0,"skip":1,"conflict":2},"rejected":1,"warnings":1,"deleted":1}
```

(Counts depend on what is already stored; the shape does not.)

Errors never return HTML. They use one problem-style envelope with a stable
machine-readable `code`:

```json
{"type":"about:blank","title":"Preview gone","status":410,"code":"preview_gone","detail":"This preview has expired or no longer exists. Upload the file again to create a new preview."}
```

Codes in use: `400 missing_file | invalid_parameter | invalid_preview_id |
upload_failed`, `404 not_found`, `405 method_not_allowed`,
`409 preview_file_mismatch`, `410 preview_gone`, `413 file_too_large`
(carries `max_bytes`), `415 unsupported_file_type`, `422 invalid_csv |
invalid_encoding`, `500 server_error | storage_error`,
`503 database_unavailable`.

Previews expire after `PREVIEW_TTL_MINUTES` (default 30); expiry deletes
the cached rows and the stored upload. There is no authentication — see
[Limitations](#limitations).

## MCP server

An optional Model Context Protocol server over stdio exposes the same core
as two tools, so an agent must look before it writes:

| Tool | Arguments | Returns |
| --- | --- | --- |
| `preview_import` | `path` | `{preview_id, filename, summary, expires_at, token}` — classifies without writing, and issues a single-use token bound to that file's SHA-256 and expiry. |
| `apply_import` | `path`, `token` | `{preview_id, summary, written}` — the same counts as the other surfaces. Refuses with a clear message when the token is missing, malformed, wrongly signed, expired, for a different file, or already used. |

Tokens are HMAC-SHA256-signed with `APP_KEY` (see Configuration; the tools
refuse to run without it). They expire with the preview TTL and are
single-use across restarts (spent tokens are recorded under
`storage/mcp/`). A failed call never terminates the server.

Run it (set a long random `APP_KEY` in `.env` first), speaking
newline-delimited JSON-RPC 2.0 on stdin/stdout:

```sh
docker compose run --rm -T mcp
```

```json
{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"my-client","version":"1.0"}}}
{"jsonrpc":"2.0","method":"notifications/initialized"}
{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"preview_import","arguments":{"path":"/app/sample/enrolments_sample.csv"}}}
```

Paths are paths **inside the container** (the repository is mounted at
`/app`), so `/app/sample/enrolments_sample.csv` works while a host path
does not. With a host PHP instead, `php bin/mcp` speaks the same protocol
with host paths.

## Input CSV

- Comma-delimited, UTF-8 (HTTP uploads are checked; a UTF-8 BOM and CRLF
  line endings are accepted). One header row, required.
- Required columns: `email`, `first_name`, `last_name`, `course_code`,
  `role`, `status`, `starts_at`, `ends_at`, `source_updated_at`. Common
  aliases are accepted (`surname` → `last_name`, `course_id` →
  `course_code`, `email_address` → `email`, `start_date` → `starts_at`, … —
  see `COLUMN_ALIASES` in `src/Import/Csv/Reader.php`). Extra columns are
  ignored. A duplicated or missing required column is a file-level error.
- `role` ∈ `student|teacher|assistant`, `status` ∈ `active|suspended`
  (matched trimmed and case-insensitively; anything else is rejected with
  the offending value in the detail).
- Emails are trimmed and lowercased, and identify the person. Names are
  required as a pair: both blank is rejected; exactly one blank is accepted
  with a warning.
- Timestamps must be ISO-8601 with a `T` separator, e.g.
  `2026-03-01T09:00:00`, `…Z`, or `…+13:00`. Offset-less values are read in
  `APP_TIMEZONE` and stored in UTC. An ambiguous DST local time resolves to
  the earlier instant; a nonexistent one is `bad_date`.
- Anything the reader cannot do (other delimiters, `Name <addr>` email
  forms) is listed under [Limitations](#limitations), not silently guessed.

## Tests

With `make` (or use the equivalent direct commands below):

```sh
make test        # PHP integration suite against a real PostgreSQL
make test-web    # typecheck + lint + component tests for the web UI
make e2e         # one Playwright browser flow (host Node + browser required)
```

Direct equivalents:

```sh
docker compose run --rm api vendor/bin/phpunit
docker compose run --rm web sh -c "npm run typecheck && npm run lint && npm test"
npm --prefix web run test:e2e
```

The PHP suite runs against a real PostgreSQL instance — there are no
database mocks, because the behaviour under test includes SQL constraints,
transactions and locking. It covers validation reasons, in-file
conflicts/duplicates, stored-state diffs, transactional apply with
rollback, concurrency (two processes), idempotency with zero writes, the
CLI contract literal, the HTTP preview/apply guard and error envelope, the
MCP handshake and token refusals, and
a generated 200,000-row file classified under the 128 MB limit.

The web tests mock only the HTTP client seam; the Playwright flow runs
against the real API and database. For the browser flow on a host without
Docker-provisioned browsers:

```sh
npm --prefix web install
npx --prefix web playwright install chromium
docker compose up -d --build   # stack must be running
make e2e                       # or: npm --prefix web run test:e2e
```

To work on the UI with a host Node instead of the container:
`npm --prefix web install && npm --prefix web run dev` serves
<http://localhost:5173> and proxies `/api` to `http://localhost:8000`
(override with `API_PROXY_TARGET`).

## Configuration

Copy `.env.example` to `.env` to override defaults. The connection is read
from the environment; nothing secret is committed.

| Variable | Default | Purpose |
| --- | --- | --- |
| `DB_HOST` | `db` | PostgreSQL host (Compose service name) |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | database name |
| `DB_USER` | `sync` | database user |
| `DB_PASSWORD` | `sync` | database password |
| `APP_TIMEZONE` | `Pacific/Auckland` | how offset-less source timestamps are read |
| `PREVIEW_TTL_MINUTES` | `30` | how long an uploaded preview stays available |
| `MAX_UPLOAD_BYTES` | `64000000` | ceiling for a preview upload, enforced on the file itself |
| `APP_KEY` | *(empty)* | secret signing MCP preview tokens; the MCP tools refuse to run until a long random value is set |

Inside the PHP config, `PREVIEW_TTL_SECONDS` (if set) overrides
`PREVIEW_TTL_MINUTES` (the test suite uses it), and the storage directories
default to `storage/previews` and `storage/uploads`
(`PREVIEW_CACHE_DIR` / `UPLOAD_DIR`).

## Limitations

Documented in full in [DECISIONS.md](./DECISIONS.md); the short version:

- No authentication/authorisation, and the HTTP server is PHP's built-in
  dev server (`php -S`) — suitable for review, not production traffic.
- Previews/uploads are local filesystem state under `storage/` (gitignored)
  for a single instance; applying remains safe because it recomputes from
  the stored upload under the database lock.
- Comma-delimited CSV only; no charset conversion (non-UTF-8 uploads are
  rejected); timestamps must be ISO-8601 with `T`.
- No durable import history or audit of rejected rows beyond a preview's
  lifetime.
- MCP tokens are single-use and expire with the preview TTL; without
  `APP_KEY` set, the MCP tools refuse rather than using a default secret.
  HTTP apply has no token by design — it is guarded by preview existence
  plus file hash (see DECISIONS.md).

## Layout

- `bin/sync` — CLI entry point (`create-schema`, `import`)
- `bin/mcp` — MCP stdio server entry point (`preview_import`, `apply_import`)
- `src/Import` — the import core (framework-free): reader, normaliser,
  validator, in-file resolver, diff, applier
- `src/Cli` — CLI adapter (text/JSON contracts, exit codes)
- `src/Http` — HTTP API (Slim) over the same core: preview, rows, rejects, apply
- `src/Preview` — streamed JSONL preview cache and expiry
- `src/Mcp` — MCP token service and stdio server over the same core
- `web/` — Vite + React + TypeScript client (`src/`, `e2e/` Playwright flow)
- `docker/` — PHP and Node images (`php -S` API, Vite dev server)
- `db/schema.sql` — idempotent schema, applied by `create-schema`
- `fixtures/` — deliberately messy CSV fixtures used by the tests
- `sample/` — the sample export referenced above

## Further reading

- [DECISIONS.md](./DECISIONS.md) — every ambiguity, its resolution, the
  alternatives rejected, and the known limitations.
- [AI_USAGE.md](./AI_USAGE.md) — where AI assistance was used, including
  mistakes it made and how they were caught.
- `.scratch/enrolment-sync/` — the spec and the ticket history this was
  built from.
