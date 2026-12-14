# 02: Row validation and rejects

**What to build:** Every row is checked before it can touch storage, and every failure is explained. The four validation reasons report the offending data line; the name-pair rule lets a single-name person through while rejecting a completely nameless record; enumerations are matched case-insensitively and an unknown value is reported with the value that was seen.

**Blocked by:** 01 (Walking skeleton: schema → CLI import)

**Status:** ready-for-agent

- [ ] Each of `invalid_email`, `missing_field`, `bad_date` and `ends_before_start` is produced by its own fixture, exactly one reason per row
- [ ] Both name parts blank is `missing_field`; one name part blank is accepted and flagged
- [ ] An unknown role or status is `missing_field` and the report names the offending value
- [ ] Role and status matching tolerates surrounding whitespace and letter case
- [ ] A file with one malformed email produces one rejected row and leaves the other rows unaffected
- [ ] Every rejection names its 1-based data line (header excluded) and never reaches storage
