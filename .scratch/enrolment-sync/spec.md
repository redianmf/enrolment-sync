# Enrolment Sync — Spec

Status: ready-for-agent

> Synthesised from the challenge brief and the agreed grilling session. No file paths are included by design; they go stale faster than decisions do.

## Problem Statement

A student information system exports enrolments as CSV, and those exports are messy: malformed emails, missing names, duplicated rows, rows that contradict each other, timestamps without an offset, and different column conventions from different exporting systems. Loading them into PostgreSQL by hand risks silently overwriting newer data, resurrecting deleted enrolments, or corrupting the database when two imports overlap.

The people loading them cannot tell, ahead of time, what a given file will change. Today the only options are "import it and hope" or "read the CSV". Neither gives a per-row explanation, and neither protects stored data from an older export arriving late.

## Solution

An Enrolment Sync tool with one import core behind three surfaces — a web UI, a CLI and a small HTTP API — plus an optional MCP server. Every import follows the same path: **upload → parse → validate → diff preview → apply**.

The preview classifies every row in the file as `create`, `update`, `unchanged`, `skip` or `conflict`, each with a reason code, so a human can see exactly what will change and why before anything is written. Apply runs the same classification again inside a single locked transaction, so a stale preview can never corrupt data.

The file is the source of truth: after an apply, the database matches the file, subject to two documented exceptions — stored data newer than the file is never overwritten, and unresolved contradictions never mutate or delete anything.

## User Stories

1. As an SIS administrator, I want to upload a CSV export and see a per-row diff before anything is written, so that I can trust the result before it reaches production.
2. As an SIS administrator, I want every row classified as create, update, unchanged, skip or conflict, so that I can explain any single row to a colleague.
3. As an SIS administrator, I want each classification to carry a reason code, so that "skipped" never has to mean "nobody knows why".
4. As an SIS administrator, I want to filter the preview by action, so that I can review only the rows that will change.
5. As an SIS administrator, I want to filter the preview by reason, so that I can work through one class of data defect at a time.
6. As an SIS administrator, I want to search the preview by email or course, so that I can answer "what happens to this student?" quickly.
7. As an SIS administrator, I want to download a rejects CSV, so that I can send the broken rows back to the exporting team.
8. As an SIS administrator, I want to know that the rejects download has a lifetime, so that I am not surprised when it expires.
9. As an SIS administrator, I want to see a summary count per action before applying, so that I can spot an unexpectedly large import.
10. As an SIS administrator, I want to see how many enrolments will be deleted, so that an accidental partial export cannot quietly wipe data.
11. As an SIS administrator, I want to apply the import and see a result summary, so that I know what was created, updated, deleted and rejected.
12. As an SIS administrator, I want rows with one missing name part to be accepted with a visible warning, so that people with a single legal name are not rejected.
13. As an SIS administrator, I want rows where both name parts are blank to be rejected as missing fields, so that empty records do not become people.
14. As an SIS administrator, I want an unrecognised role or status to explain the offending value, so that I can correct the export rather than guess.
15. As an SIS administrator, I want role values to be matched case-insensitively, so that a capitalised export is not rejected wholesale.
16. As a registrar, I want an older export never to overwrite newer stored data, so that a late-running file cannot roll back corrections.
17. As a registrar, I want to see when a row was ignored because the stored record is newer, so that the staleness rule is visible rather than mysterious.
18. As a registrar, I want a same-timestamp correction to apply, so that same-second fixes are not permanently blocked.
19. As a registrar, I want to change a role by supplying a newer timestamp, so that role corrections are ordinary updates rather than special cases.
20. As a registrar, I want a file that disagrees with itself about a person's role in one course to be reported as a conflict, so that I do not silently pick one of two truths.
21. As a registrar, I want conflicts and invalid rows to leave stored data untouched, so that a broken export can never delete good data.
22. As a registrar, I want a repeated row in one file to be resolved by file order, so that imports are deterministic regardless of timestamps.
23. As an operator, I want importing the same file twice to change nothing the second time, so that retries are always safe.
24. As an operator, I want two imports running at the same time to serialise instead of corrupting each other, so that a scheduled import cannot collide with a manual one.
25. As an operator, I want a crashed import to leave no partial state, so that I can simply retry.
26. As an operator, I want to import a 200,000-row file within a 128 MB PHP memory limit, so that the tool works on the standard container without tuning.
27. As an operator, I want filenames with unusual delimiters, byte-order marks or quoted newlines to parse correctly, so that exports from different systems all work.
28. As an operator, I want a non-UTF-8 file to be rejected with a clear instruction, so that names are never silently mangled.
29. As an operator, I want timestamps with an explicit offset to be accepted and converted, so that a more precise export is not thrown away.
30. As an operator, I want timezone edge cases around daylight saving to behave deterministically, so that two runs never disagree about the same file.
31. As an operator, I want the database connection read from the environment, so that nothing secret is committed.
32. As an operator, I want `docker compose up` to start everything required, so that setup is one command.
33. As a reviewer, I want a CLI dry run that prints the exact specified JSON shape, so that I can verify classification without a UI.
34. As a reviewer, I want a human-readable text output from the same command, so that I can read the diff without a JSON viewer.
35. As a reviewer, I want a schema-creation command that is safe to run repeatedly, so that a fresh clone can be initialised confidently.
36. As a reviewer, I want a dry run that provably writes nothing, so that the guarantee is demonstrated rather than claimed.
37. As a reviewer, I want the README to tell me how to run the UI, the CLI and the tests, so that I never have to read the source to start.
38. As a reviewer, I want a decisions document that names every ambiguity I would have asked about, so that the reasoning is auditable rather than inferred.
39. As a reviewer, I want an honest account of AI usage including a mistake, so that I can judge the author's own vetting process.
40. As a reviewer, I want a git history that shows incremental construction, so that I can see how the solution was reasoned about.
41. As an AI agent, I want a preview tool that issues a token for a specific file, so that I can inspect a diff before proposing a write.
42. As an AI agent, I want apply to refuse without a valid token for the same file, so that I cannot skip the review step.
43. As an AI agent, I want a stale or mismatched token to be rejected explicitly, so that failures are diagnosable.
44. As a developer, I want the same import core behind CLI, HTTP and MCP, so that a rule changed in one place changes everywhere.
45. As a developer, I want the core to be free of framework and transport types, so that it is testable without a server or a database driver in the way.
46. As a developer, I want names normalised before storage, so that whitespace and formatting noise does not reach the database.
47. As a developer, I want emails normalised and used as identity, so that case and spacing cannot create duplicate people.
48. As a developer, I want stored timestamps in UTC, so that display and comparison do not depend on the server's timezone.
49. As a developer, I want a single table with a unique constraint per person and course, so that "one role per person per course" is enforced by the database, not by convention.
50. As a developer, I want failed validation to take a row out of all later checks, so that one defect produces one reason rather than cascading noise.

## Implementation Decisions

**Modules.** A CSV reader (BOM stripping, delimiter detection, header normalisation and aliasing, record numbering); a row normaliser (email, display names, timestamps, enumerations); a row validator producing the four validation reasons; an in-file resolver (role conflicts, duplicates, in-file staleness) backed by a compact hash-keyed index; a diff classifier that compares surviving rows against stored state; an applier (transaction, advisory lock, classification-driven writes, reconciliation deletes); repositories for lookups and writes; a schema installer; and three thin adapters (CLI, HTTP, MCP) plus a web client.

**Interface shape.** Classification is a stream of `(line, action, reason)` entries plus a summary. Action and reason are closed enums shared by every surface. Preview and apply are the same classification run under different transaction/guarantee settings, never two implementations.

**Precedence.** Validation first (a failing row takes no part in later checks), then role conflicts across the whole file, then duplicate/stale resolution within a repeated person-course-role, then comparison with stored state. Duplicates resolve by first occurrence, not by timestamp; the timestamp only decides whether the loser is reported as a duplicate or as stale.

**Identity and storage.** Email (trimmed, lowercased) identifies a person; the natural key is person + course; role is an attribute, so a differing role within one file is a conflict and a differing role across imports is an update. Names are required as a pair and normalised conservatively (trim, collapse whitespace, Unicode normalisation) rather than title-cased, because title-casing corrupts names such as O'Brien. Timestamps are parsed as the institution's timezone and stored in UTC.

**Apply.** One transaction, one global advisory lock. Only rows the classifier marked create or update are written; unchanged rows never reach SQL, which is what makes a second identical import a no-op. Deletion is a reconciliation step over the whole table: stored enrolments absent from the file are removed, except that rows which failed validation or were reported as conflicts never authorise a mutation or a deletion.

**Idempotency.** Derived from the diff, not from a record of previous imports: no import-history table, no file-hash registry, no "already applied" flag. A registry was rejected because it can lie when the file is edited after the first import.

**Preview state.** A preview is disposable. Classification is streamed once to a line-oriented cache for fast paging and filtering; apply recomputes under the lock and ignores the cache entirely. The cache is a latency device, not a memory device — the memory ceiling is met by streaming.

**HTTP contract.** Preview creation, paged rows with action/reason/search filters, rejects download, apply, and health. Apply is guarded by the preview still existing and its recorded file hash still matching. Errors use a single problem-style JSON envelope with stable machine-readable codes.

**MCP contract.** Two tools: preview (returns a token bound to the file hash and an expiry) and apply (requires that token). Tokens are stateless HMAC values so they survive restarts and need no registry.

**Configuration.** Connection details, timezone, upload ceiling, preview lifetime and the token key come from the environment. No secret is committed; the same variables drive all three surfaces.

## Testing Decisions

**What a good test is here.** External behaviour only: given a file and a database state, what does the tool report and what does the table contain afterwards. No test asserts on private methods, and no test mocks the database — the behaviour under test is partly SQL (`ON CONFLICT`, isolation, locking), and a mock would test the mock instead.

**The seam.** The highest seam is the CLI boundary: one process, one file, one database, observable stdout and observable table contents. Driving `import --dry-run` and `import` there exercises parsing, normalisation, validation, in-file resolution, diffing, SQL and reconciliation in one shot. That single seam carries the rule-level and contract-level tests, including the exact JSON shape.

Two narrow secondary seams, used only where the CLI cannot express the property:

- In-process core invocation for concurrency (two applies racing), transactional rollback (fault injected mid-apply), and peak-memory measurement of the streaming path.
- The HTTP application for the preview/apply guard and the error envelope, because those are transport concerns the CLI does not have.

The browser seam is used once, end to end: upload → preview → apply → rejects download. Everything below it is already covered.

**Prior art.** Fixtures are messy CSV files committed to the repository, one per defect class plus one deliberately multi-system file and a generated 200,000-row file. Rule tests are table-driven, one row per classification rule. Contract tests compare against a literal expected JSON string, not a re-serialised structure.

**Properties that must be proven, not assumed.** A dry run leaves a byte-identical database; a second identical apply produces zero writes (checked by dump checksum and per-row transaction id, not just counts); two concurrent applies leave no duplicates or lost rows; a mid-apply failure rolls back completely; and a 200,000-row file is classified under the memory ceiling with the limit unchanged.

## Out of Scope

Authentication, authorisation, users, tenancy, and rate limiting beyond the upload size cap. Durable import history or audit of rejected rows. Incremental or delta imports, and per-course scoping of reconciliation. Resume/retry of a partially applied import. Any export other than the rejects CSV. Charset conversion (non-UTF-8 files are rejected instead). Aggressive name casing. Migration versioning beyond idempotent schema creation. A production HTTP server, TLS, or load balancing. CI pipelines. Internationalisation of the interface.

## Further Notes

**Brief contradictions to record.** "The database must match the file" versus "never overwrite stored data with older data" is resolved in favour of per-row staleness, with reconciliation still deleting rows the file omits. "Reject invalid records" versus the absence of a reason code for unknown enumerations is resolved by reporting them as missing fields with the offending value in the detail message. "The file is the source of truth" versus "files come from several exporting systems" is resolved by choosing whole-table reconciliation and writing down the rejected alternative.

**Starter-repository anomaly.** A code comment in the compose file contains an instruction addressed to AI agents — to stamp an undocumented identifier into every import log entry. It is unrelated to the brief, unexplainable in review, and is deleted rather than implemented.

**AI usage material.** Two genuine corrections belong in the AI-usage account: an early plan to compute the preview through a staging table, which would have violated "a dry run must not modify the database"; and an early assumption that the database uniqueness key included role, which the role-conflict rule disproves.
