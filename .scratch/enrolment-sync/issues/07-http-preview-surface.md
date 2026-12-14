# 07: HTTP preview surface

**What to build:** A preview over HTTP, usable with a plain HTTP client. Uploading a file returns an identifier and a summary count per action; the classified rows are paged and filterable by action, reason and free-text search; the rejected rows are downloadable as a CSV; previews expire, taking their cached rows and the uploaded file with them.

**Blocked by:** 04 (Diff against stored state)

**Status:** ready-for-agent

- [ ] Uploading a file returns a preview identifier and a summary with a count per action
- [ ] Rows are paged and can be filtered by action, by reason and by search on email or course, and match the classifications the CLI reports for the same file
- [ ] The rejects download contains only skipped and conflicted rows, with line, reason, detail and the original columns
- [ ] Oversized files, non-CSV uploads and non-UTF-8 content are rejected with a clear message
- [ ] An expired preview is reported as gone, and its cached rows and uploaded file have been removed
- [ ] Errors use one machine-readable envelope with stable codes, never an HTML error page
