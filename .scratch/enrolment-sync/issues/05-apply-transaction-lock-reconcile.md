# 05: Apply: transaction, lock, reconcile

**What to build:** Applying makes the database match the file, safely. Creates and updates are written, enrolments absent from the file are removed, incompatible or invalid rows change nothing, and everything happens in one transaction that a second concurrent apply cannot interleave with. A failure part-way leaves the database exactly as it was.

**Blocked by:** 04 (Diff against stored state)

**Status:** ready-for-agent

- [ ] Apply writes only the rows classified as create or update; unchanged rows are never written
- [ ] Stored enrolments absent from the file are deleted
- [ ] Rows that are invalid, duplicates, stale or conflicted never cause a create, update or delete — including a person-course that exists only as a conflict, which stays untouched
- [ ] Two applies started at the same time serialise; neither produces duplicates nor loses rows
- [ ] A failure injected mid-apply leaves no partial state
- [ ] A second identical apply reports zero creates, zero updates and zero deletions, and the database is byte-identical afterwards
