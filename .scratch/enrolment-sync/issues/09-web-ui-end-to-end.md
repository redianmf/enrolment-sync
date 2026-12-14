# 09: Web UI end to end

**What to build:** The full flow in a browser: upload a file, see what will change and why, apply it, see the result, and download the rows that need fixing. The preview makes the risky parts obvious — how many enrolments will be deleted, which rows were ignored because stored data is newer, and why each conflict exists.

**Blocked by:** 08 (HTTP apply surface)

**Status:** ready-for-agent

- [ ] Upload shows progress and reports file-level errors in place
- [ ] The preview shows a summary per action, including the deletion count, and a table filterable by action, reason and search
- [ ] Every conflict and skip row states its reason in plain language, including the stored timestamp when a row is stale
- [ ] Applying shows the result counts, and the rejects download is offered with its expiry stated
- [ ] The deletion count is visible before the apply action is taken
- [ ] A 20 MB file uploads without timing out; type checking and linting are clean; component tests plus one browser test cover the flow
