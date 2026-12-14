# 04: Diff against stored state

**What to build:** Surviving rows are compared with what is already stored, producing the remaining classifications. A row absent from storage is a create; an identical row is unchanged; a row with newer or equal timestamps is an update; a row whose timestamp is older than the stored one is skipped and reported as stale, with the stored timestamp visible. Nothing is written yet — the dry run is the deliverable.

**Blocked by:** 03 (In-file resolution)

**Status:** ready-for-agent

- [ ] Absent row → `create` / `ok`; identical row → `unchanged` / `ok`; differing newer or equal row → `update` / `ok`; differing older row → `skip` / `stale_source`
- [ ] Equal timestamps with differing values update, and the stored timestamp is shown when a row is skipped as stale
- [ ] A dry run leaves the database byte-identical, verified by a dump checksum
- [ ] Importing the same file a second time produces no creates and no updates
- [ ] Lookups are batched, and a 200,000-row dry run completes within the memory limit
- [ ] An email differing only in letter case matches its stored row instead of creating a second person
