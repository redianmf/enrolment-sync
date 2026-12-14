# AI usage

An honest account of where AI assistance was used in building this project,
including places its output was wrong, how that was noticed, and what
changed. I (the repository owner) directed the work, made the product
decisions in the grilling/spec stage, reviewed the changes ticket by ticket,
and ran the verification. Most code was drafted by an AI coding assistant
(Muse Ember, via OpenCode) working ticket by ticket from the spec in
`.scratch/enrolment-sync/`, with the test suites as the acceptance gate at
every step. Commits are in my name because they were made from my working
copy after review; the history is grouped by task (`feat:`/`test:`/`fix:`/
`docs:`/`chore:`) so the sequence can be audited.

## Where AI helped

- **Synthesis and planning.** Turning the challenge brief into
  `.scratch/enrolment-sync/spec.md` (the contradictions, precedence rules and
  user stories in `DECISIONS.md` started life there) and breaking the work
  into eleven tracer-bullet tickets under `.scratch/enrolment-sync/issues/`.
- **The import core.** The framework-free PHP core in `src/Import` — CSV
  reader, DST-aware normaliser, validator, in-file resolver, stored-state
  diff, and the transactional applier with advisory lock and reconciliation —
  was implemented iteratively, ticket by ticket, each step driven by failing
  tests first (messy CSV fixtures under `fixtures/`).
- **Surfaces.** The Slim HTTP API (preview cache streamed through an importer
  observer, problem-style error envelope), the exact CLI JSON/text contracts,
  the React/TypeScript web UI with its component tests and one
  Playwright flow, and the MCP stdio server with its single-use HMAC token
  gate.
- **Verification loops.** Running the real suites in Docker (PHPUnit against
  PostgreSQL, `tsc` + ESLint + Vitest, Playwright against the live stack),
  reading the failures, and fixing them — a large share of the commits are
  that loop made visible.

## Where the AI's output was wrong, and what changed

### 1. The preview was first planned through a database staging table

An early plan computed previews by staging rows in a PostgreSQL table. That
would have **written to the database during a dry run**, violating the
brief's "a dry run must not modify the database", which is the single
guarantee the tool exists to make. It was noticed by re-reading the brief's
dry-run requirement against the plan, not by a test. The plan was rewritten:
previews stream the *dry-run classification* to a JSONL cache on disk
(`DECISIONS.md` D22–D23), and apply recomputes from the uploaded file under
the lock, ignoring the cache entirely.

### 2. The database uniqueness key was first assumed to include role

An early schema draft put `role` in the unique key
(`UNIQUE (email, course_code, role)`). The brief's role-conflict rule
disproves it: one person in one course has conflicting role claims in a
file *because* there can only be one stored enrolment for that
person-course, whose role is an attribute — a differing role in a later file
is an update, two roles in one file are a conflict. The key is
`UNIQUE (email, course_code)` (`db/schema.sql`), and the conflict/duplicate
fixtures in `fixtures/` pin that semantics.

### 3. `ProblemException` redeclared `Exception::$code` (ticket 07)

The first HTTP error type declared a promoted `readonly string $code`
property. `Exception::$code` already exists and is not readonly, so PHP
fatally rejected the class on load — the whole test suite stopped at parse
time. The property was renamed to `$errorCode` (the wire field stays
`code`), which is why the property and the JSON key deliberately differ.

### 4. React state was synchronised in effects (ticket 09)

The first preview panel reset the page and set a loading flag from inside
`useEffect`. The strict React Hooks lint (`react-hooks/set-state-in-effect`)
rejected both as cascading-render hazards. Rather than suppressing the rule,
the panel was restructured: filter changes reset the page in the event
handlers, and rows are stored with the query key that produced them, so
"loading" is *derived* by comparing keys instead of being set from an
effect. That also made stale-response handling simpler to reason about.

### 5. The browser test located the filter by a label Playwright couldn't settle

The Playwright flow used `getByLabel('Action', { exact: true })`, which
timed out after 120s: the table's "Action" column header makes the label
text ambiguous for that locator even though the combobox exists in the
accessibility tree (confirmed from the failure's page snapshot). Switching
to role locators (`getByRole('combobox', { name: 'Action' })`) made the flow
pass in ~5s. Lesson recorded in the test: locate by role, not by a label
string that also appears as a column header.

### 6. The UTF-8 upload validator was correct but far too slow (ticket 09)

The first streaming UTF-8 check looped over every byte in PHP. It was
*correct* — the non-UTF-8 rejection test passed — but a measured 21 MB /
170,000-row upload took over two minutes end-to-end (the validator was only
part of that; classification itself is CPU-bound by design, see
`DECISIONS.md`). The validator was replaced with chunked
`mb_check_encoding`, carrying a multibyte sequence split across a read
boundary into the next chunk, with a new test (`€` is three bytes, so a long
run is split across the 64 KiB boundary wherever it starts) pinning the
carry-over behaviour. The lesson: "passes the tests" was not evidence of
"fast enough"; only the measurement showed it.

Two smaller instances of the same pattern are in the ticket-09 commits: a
Vitest configuration that let the container discover the Playwright spec and
run it under the wrong runner (fixed by scoping `test.include` to `src/**`),
and a test that waited for a preview heading which an immediately-expiring
preview had already replaced with the upload screen (fixed by waiting for the
expiry notice itself).

## How the output was vetted

AI-drafted code was not trusted on its own say-so. Every ticket had to pass,
in Docker, against real infrastructure:

- **PHP:** the PHPUnit integration suite against a real PostgreSQL 16 — no
  database mocks, because the behaviour under test *is* SQL (constraints,
  transactions, `pg_advisory_xact_lock`). Highlights: the CLI JSON contract
  asserted against a literal expected string; a dry run proven to leave the
  database unchanged; idempotency proven by per-row `xmin` as well as counts;
  two real processes racing applies; a mid-apply fault proving rollback; and
  a generated 200,000-row file classified under the 128 MB limit with the
  limit asserted unchanged.
- **HTTP:** the Slim application driven in-process with real multipart
  uploads against the real database — including CLI-parity (HTTP rows must
  match CLI JSON exactly), preview expiry deleting its files, hash-mismatch
  refusal, corrupted-cache apply, and the error envelope never returning HTML.
- **Web:** `tsc --noEmit` (strict), ESLint strict-type-checked, Vitest
  component tests over a fake HTTP client seam, and one Playwright flow
  against the live stack (upload → preview → filters → apply → rejects).
- **Manual / clean-clone checks:** `docker compose up` from scratch, the
  documented CLI/API commands, and a ~21 MB upload through the web proxy.

## What AI use did not do

- It did not make the product decisions. The precedence rules, the
  brief-contradiction resolutions, the original "cut the MCP server" call
  and the later decision to build it after the docs were human decisions
  recorded in the spec and `DECISIONS.md`; the assistant implemented and
  stress-tested them.
- It did not get a free pass on documentation accuracy: `DECISIONS.md` and
  the README were written against the *shipped* behaviour (source and tests),
  which is why they record deviations from the early plan — comma-only
  parsing, no `Name <addr>` extraction, no Unicode NFC — instead of
  repeating the plan's claims. (The MCP server was initially documented as
  cut, then built, and the docs were updated to say so rather than left
  stale.)
