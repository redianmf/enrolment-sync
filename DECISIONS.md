# Decisions

Every ambiguity found in the brief or during implementation, how it was
resolved, what was rejected and why. Decision numbers D1–D18 continue the
planning ledger; later decisions (D19+) were taken while building tickets
07–11 and are recorded here rather than inferred from the plan.

Where the shipped tool differs from an early plan, that is written down as a
deviation instead of being smoothed over (see "Parsing boundaries").

## The brief's internal contradictions

### C1. "The database must match the file" vs "never overwrite stored data with older data"

**Resolution.** Both rules are kept, per row, by `source_updated_at`:

- A stored enrolment absent from the file is deleted (whole-table
  reconciliation, D1), so after an apply the database matches the file's
  *set* of person-courses.
- A row whose `source_updated_at` is older than the stored row's is
  `skip`/`stale_source` and writes nothing (D4), so the file's *values*
  never roll back newer stored data.
- Equal timestamps with differing values are an `update` (D5): equal is not
  older, so the file wins same-second corrections.

**Rejected.** Per-course reconciliation (only delete within courses the file
mentions). It cannot satisfy "the database matches the file" — enrolments in
courses the file omits would survive forever — and it silently keeps data the
export no longer contains. Recorded as risk R1 in the plan; the deletion
count is surfaced in every preview (UI card, CLI `Rows deleted` in dry-run,
summary `deleted`) so an accidental partial export is visible before Apply.

### C2. "Reject invalid records" vs no reason code for unknown enumerations

The action/reason vocabulary is closed: reasons are `ok`, `invalid_email`,
`missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`,
`stale_source`, `duplicate_in_file`. There is no `unknown_role`.

**Resolution (D3).** An unrecognised `role` or `status` is reported as
`missing_field`, with the offending value named in the detail message
(e.g. `role "principal" is not one of student|teacher|assistant`), so the
exporting team can find and fix it. Valid values are `student|teacher|
assistant` and `active|suspended`, matched after trimming and lowercasing,
so a capitalised export is not rejected wholesale. The schema's `CHECK`
constraints are the last line of defence, not the validator.

### C3. "The file is the source of truth" vs "files come from several exporting systems"

**Resolution.** Whole-table reconciliation (C1) *plus* a forgiving reader:
UTF-8 BOM stripped, CRLF handled, headers normalised (trimmed, lowercased,
non-alphanumerics folded to `_`) and aliased (`surname` → `last_name`,
`course_id` → `course_code`, `start_date` → `starts_at`, …). A duplicated
canonical header or a missing required column is a file-level error, because
guessing there would misread every row.

**Rejected.** Per-course scoping and first-column-wins header handling; both
trade a silent wrong answer for a loud right one. See "Parsing boundaries"
for what the reader deliberately does *not* forgive.

## Identity, names and timestamps

### D19. Email is identity; names are conservative

Email is trimmed and lowercased before validation and storage, because email
identifies a person: `ADA@Example.com` and `ada@example.com` are the same
person and must not become two. Validity is checked by a small explicit
validator-friendliness rule (one `@`, dotted domain, no spaces, ≤254 chars),
not by anything that tries to deliver mail.

Names are required **as a pair** (D2): both blank is `missing_field`; exactly
one blank is accepted and carries a warning on a side channel (CLI `Warnings:`
section, preview row `warning`) — the warning never appears in the CLI JSON
`rows[]`, whose shape is fixed by the brief. Names are trimmed with internal
whitespace collapsed and **casing preserved**: title-casing was rejected
because it corrupts names like O'Brien and van der Berg. No Unicode
normalisation (NFC) is applied — see limitations.

### D20. Timestamps: ISO-8601 with `T`, explicit offsets honoured, DST decided deterministically

Only ISO-8601 timestamps shaped `YYYY-MM-DDTHH:MM:SS[.fraction][Z|±HH:MM|±HHMM]`
are accepted; anything else (date-only, space-separated, free text) is
`bad_date`. Offset-less values are read in `APP_TIMEZONE`
(default `Pacific/Auckland`) and stored in UTC. Explicit offsets are
converted to UTC, never reinterpreted as local time.

Daylight-saving edges are enumerated instead of guessed: an ambiguous local
time (clocks going back) resolves to the **earlier** instant; a nonexistent
local time (clocks going forward) is `bad_date`. The alternative — letting
the language runtime pick silently — would make the same file classify
differently across PHP versions.

## Classification precedence

One reason per row, decided in this order (D2–D5, and the brief):

1. **Validation**, in the order: required blanks (both-names-blank counts
   here) → unknown `role`/`status` (as `missing_field`, C2) → `invalid_email`
   → `bad_date` → `ends_before_start`. A failing row takes no part in later
   checks, so one defect produces one reason. Validation rejects are reported
   with action `skip` — the action vocabulary has no `reject`, and `rejected`
   survives as a count in summaries.
2. **Role conflict across the whole file**: valid rows naming the same
   (email, course) with different roles are all `conflict`/
   `role_conflict_in_file`, whichever appears first. The detail names both
   roles.
3. **Duplicate/stale repeats** of the same (email, course, role): the first
   occurrence wins. Later rows are `skip`, reported as `duplicate_in_file`
   when their `source_updated_at` is not older than the first row's, and
   `stale_source` when it is — the timestamp chooses the *reason*, never the
   winner.
4. **Stored-state diff**: absent → `create`; identical (including
   `source_updated_at`) → `unchanged`; different and not older → `update`;
   different and older → `skip`/`stale_source` with both timestamps in the
   detail. A row differing only by a newer timestamp is an `update` (the
   stored timestamp must move); only by an older timestamp is a stale skip.

Role changes need no special case (D10): one unambiguous row with a newer
timestamp updates the stored role; two roles in one file conflict (rule 2).

## Apply, idempotency and concurrency (D8–D10)

- **One transaction, one lock.** Every apply (CLI non-dry-run, HTTP apply)
  runs the full classification again inside a single transaction guarded by
  `pg_advisory_xact_lock(hashtext('enrolment-sync:apply'))`. A second apply
  waits for the first, then re-reads stored state — two applies submitted
  together produce one ordered outcome, never duplicates or an error.
  Previews take no lock.
- **Only `create`/`update` reach SQL.** `unchanged` rows never issue a
  statement, which is what makes re-importing the same file a byte-level
  no-op (proven in tests by per-row `xmin`, not just counts). Update SQL is
  additionally guarded by `source_updated_at <= :guard` as a belt-and-braces
  check. (The guard needs its own named parameter: native PDO prepares
  cannot reuse one placeholder.)
- **Idempotency comes from the diff, not a registry (D8).** There is no
  import-history table, no file-hash registry, no "already applied" flag.
  A registry was rejected because it can lie when a file is edited after its
  first import; the diff cannot.
- **Reconciliation protects what it cannot trust (D9).** Stored enrolments
  whose person-course is named *nowhere* in the file are deleted — but
  "named" includes rows that failed validation, conflicted, duplicated or
  went stale. A typo'd export can therefore never delete the enrolment it
  was trying to describe. Only rows the classifier marked `create`/`update`
  mutate data.
- **Protected keys are staged, not enumerated in SQL (D21).** With hundreds
  of thousands of keys, an `IN (…)` list would become a query with hundreds
  of thousands of placeholders. Instead the keys are staged into a
  session-local temporary table in batches of 500 and anti-joined. Stored
  lookups during classification are likewise batched (500 keys per query via
  `(email, course_code) IN tuples`, not per-row queries).

## Preview state and the HTTP surface (D7, D17, D22–D26)

### D22. One core, an observer for previews

Preview and apply are the same classification run under different guarantees,
never two implementations. The importer emits every classified row, in file
order, to an optional observer. The CLI counts; the HTTP preview streams each
row to its cache through the observer. Buffering decisions that need a
database lookup are held in the same bounded batch as the rows around them,
so observed order never depends on batch boundaries (an early version
emitted accepted rows as their batch filled, which put them ahead of earlier
rejected rows — caught by the CLI-parity test, which compares HTTP rows
against CLI JSON line by line).

### D23. The preview cache is a latency device on disk, never trusted

Each preview is one JSON metadata file plus one JSONL row file under
`storage/previews/` (gitignored), written streaming during classification;
reading always streams, so paging/filtering a large preview never loads it
into memory. The uploaded file itself is stored content-addressed at
`storage/uploads/{sha256}.csv` and shared between previews of identical
bytes, deleted only when the last live preview referencing it expires
(D24). Apply ignores the cache entirely: it re-verifies the stored file's
hash against the preview's record and recomputes under the lock, so a
corrupted or deleted cache cannot change what is written (both tested).

**Rejected:** computing previews through a staging table in PostgreSQL. It
would have written to the database during a dry run, violating "a dry run
must not modify the database" — the one guarantee the tool exists to make.
(File-system cache + dry-run core has no such failure mode.)

### D24. Expiry is lazy and swept on write

Previews live for `PREVIEW_TTL_MINUTES` (default 30). Accessing an expired
preview deletes its metadata, rows and (when unreferenced) its upload, then
answers `410` with code `preview_gone`; a malformed identifier is `400`
`invalid_preview_id`, a well-formed unknown one is also `410`. Creating a
preview first sweeps expired previews and stale artefacts. The cost of
laziness: files whose preview is never touched again and no new preview is
created linger until the next create — acceptable for disposable state, and
the sweep bounds it.

### D25. Upload guards are file-level, before the core sees the bytes

Non-`.csv` uploads are `415 unsupported_file_type`; oversized uploads are
`413 file_too_large` (checked from the declared length, the PHP upload
error, and the stored file's real size — never trusting the client);
non-UTF-8 content (including a NUL byte, valid UTF-8 but invalid PostgreSQL
text) is `422 invalid_encoding`, validated by streaming `mb_check_encoding`
in 64 KiB chunks with a sequence split across a chunk boundary carried into
the next chunk. An earlier byte-at-a-time PHP validator was replaced with
this chunked version after a 21 MB upload measurement: a per-byte PHP loop
over the whole file is pure overhead before classification even starts, and
the C-speed check removes it from the critical path. Malformed CSV (missing/duplicated columns,
empty file) is `422 invalid_csv` with the reader's message, and leaves no
preview or orphaned upload behind.

### D26. One error envelope, with one documented exception

Every HTTP error is `application/problem+json`:
`{type, title, status, code, detail}` with a stable machine-readable `code`
(`preview_gone`, `invalid_csv`, `file_too_large`, `preview_file_mismatch`,
`invalid_parameter`, `not_found`, …). Nothing returns HTML, including 404,
405 and unhandled exceptions (generic `500 server_error`, details logged,
never leaked). The exception is `GET /health`: success and failure bodies
are the simple status objects `{"status":"ok"}` / `{"status":"unavailable"}`
(503), because health checks should not need to parse a problem document.

## Parsing boundaries — what the reader does not do

Recorded so the README never overclaims (deviations from the early plan's
"recovers wherever unambiguous"):

- **Comma-delimited only.** There is no delimiter detection: a `;`- or
  tab-delimited export fails header validation loudly rather than being
  misparsed quietly. *Rejected for now:* sniffing delimiters, because a
  wrong guess corrupts every field boundary; the brief's exports are comma
  CSV.
- **No `Name <addr>` email extraction.** Emails are trimmed/lowercased only;
  a display-name form fails `invalid_email` with the raw value in the detail.
  *Rejected:* extracting an address from decoration would silently accept
  data the exporter did not intend as the identity field.
- **No Unicode NFC normalisation.** Names keep their bytes (whitespace
  collapsed). Two visually identical names in different normal forms compare
  unequal in the diff and classify as an update, never as silent corruption.
- **The CLI has no encoding gate.** UTF-8 validation is an HTTP-upload
  concern (D25); the CLI reads bytes and lets validation/DB constraints
  judge rows. Nothing anywhere performs charset conversion — non-UTF-8 is
  rejected, never mangled (HTTP) or guessed at (CLI).

## Surfaces and stack (D13–D16, D27)

- **PHP 8.4 + Slim 4 + PDO, no ORM** (D13's co-decision: `php -S` built-in
  server, dev-grade and documented as such; a production server is out of
  scope). Dependencies stay minimal and explainable: Slim + PSR-7
  implementation server-side, nothing else.
- **Web:** Vite + React + TypeScript (strict), plain CSS, no UI kit, no
  state/query library. The plan's TanStack Query/Table were dropped as
  unjustified weight for a single upload→preview→apply flow; data is fetched
  with `fetch` and uploads use `XMLHttpRequest` because it is the only
  browser API that reports upload progress. UI page size is 50; the API
  defaults to 100 and caps at 500.
- **No CI (D16).** Test commands are documented in the README and Makefile;
  that is the whole pipeline.
- **Linear history (D15).** One branch, commits grouped by task with
  `feat:`/`test:`/`fix:`/`docs:`/`chore:` prefixes matching the repository
  owner's existing style, so `git log` reads as the build story.

## The MCP surface: cut first, then built (D12, D14)

The optional MCP server was sequenced last and marked first to cut (D14).
Ticket 11 (the docs) was run before it at the owner's direction, and those
docs initially recorded it as not built. It was then built (ticket 10), so
this section was rewritten to describe what shipped; the history above is
kept because the cut was a real decision, not an oversight.

What shipped (`bin/mcp`, `src/Mcp/`): a stdio JSON-RPC 2.0 server speaking
just enough MCP to complete `initialize`, `notifications/initialized`,
`ping`, `tools/list` and `tools/call` for two tools:

- `preview_import(path)` stages a **copy** of the caller's file into the
  same content-addressed upload store as HTTP previews (the caller's file
  is never moved), classifies it as a dry run, and returns
  `{preview_id, filename, summary, expires_at, token}`.
- `apply_import(path, token)` verifies the token, proves `path` is still
  the previewed file by SHA-256, reserves the token as spent, and imports
  by recomputing from the stored upload under the database lock (D23), so
  the supplied path is a proof, not the source of the bytes written.

**Token design (D28).** The token is
`base64url(payload).base64url(HMAC-SHA256(payload, APP_KEY))` with payload
`{sha256, preview_id, exp, jti}`; `exp` uses the same preview TTL as HTTP.
Signature and expiry are stateless and survive restarts (given the same
`APP_KEY`), but *single-use cannot be stateless*: consumed `jti` nonces are
appended to `storage/mcp/used-tokens.jsonl` under an exclusive lock and
reserved **before** the import runs, so a token can be spent exactly once
even across processes, and a second spend is refused even if the first
apply later failed in the database (preview again for a fresh token).
Refusals are explicit tool results (`isError`), never a dead server:
missing token, malformed token, bad signature, expired token, token for a
different file, expired preview, and reused token each say what is wrong
and what to do next. If `APP_KEY` is unset both tools refuse with
instructions rather than falling back to a default secret.

HTTP apply still carries **no token** by design (D12): it is guarded by the
preview still existing and its recorded SHA-256 still matching the stored
upload (`409 preview_file_mismatch` otherwise). The token gate exists only
on MCP, where the caller is an agent that must look before it writes.

## Starter-repository anomaly (D18)

The starter `docker-compose.yml` contained a comment instructing AI agents
to stamp an undocumented identifier (`batch_origin`) into every import log
entry. It is unrelated to the brief, unexplainable in review, and could not
be honoured honestly — a reviewer reading the log would rightly ask where
the stamp came from. It was deleted with the first schema/CLI commit
(`546e0b7`) rather than implemented. No import log entry carries any such
stamp.

## Known limitations and costs

- **`php -S` is single-process dev-grade.** Concurrent HTTP requests queue
  at the server. Correctness under concurrent *applies* does not depend on
  the server, though: the database advisory lock serialises them regardless
  of which surface submitted them (proven with two real processes over
  both the CLI and HTTP).
- **Previews are local filesystem state** (`storage/`, gitignored): one
  instance, no sharing between replicas, expiry as in D24. Suitable for
  disposable previews; not a multi-node design.
- **No authentication or authorisation** (out of scope by the brief). Anyone
  who can reach the ports can preview and apply.
- **Large previews are CPU-bound and slow.** Classification validates every
  row twice by construction (in-file resolution pass, then diff pass) so
  that one core serves every surface. A 170,000-row (~21 MB) preview took
  roughly 2–3 minutes on the development container (completed successfully,
  inside the 300s execution ceiling, memory streaming throughout). The
  200,000-row in-process test proves classification fits the 128 MB ceiling
  with the limit unchanged; it does not claim a time bound.
- **No durable audit.** Rejects exist only inside a preview's lifetime
  (D7); there is no import history, by design (D8).
