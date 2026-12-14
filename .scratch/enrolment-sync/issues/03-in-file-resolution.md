# 03: In-file resolution

**What to build:** A file that disagrees with itself is resolved deterministically before any comparison with stored data. A person enrolled twice in one course with different roles is a conflict on every one of those rows. A repeated person-course-role keeps the first occurrence and reports the later one as a duplicate, or as stale when the later one carries an older timestamp. The whole pass stays inside the 128 MB memory limit for a 200,000-row file.

**Blocked by:** 02 (Row validation and rejects)

**Status:** ready-for-agent

- [ ] Two rows sharing an email and course with different roles are both `conflict` / `role_conflict_in_file`
- [ ] A repeated person-course-role keeps the first occurrence; the later row is `skip` / `duplicate_in_file`
- [ ] A later repeat with an older timestamp is `skip` / `stale_source`
- [ ] A row that fails validation takes no part in conflict or duplicate detection
- [ ] A 200,000-row file is classified with peak memory under the 128 MB limit, with the limit unchanged
- [ ] Classifying the same file twice produces an identical result
