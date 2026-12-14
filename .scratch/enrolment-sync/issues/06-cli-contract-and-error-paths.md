# 06: CLI contract and error paths

**What to build:** The CLI becomes the surface a reviewer can trust without reading the source. The JSON output is exactly the specified shape, the text output is readable, and every error — missing file, unreadable file, malformed CSV, bad arguments, database unavailable — produces a clear message and a meaningful exit code rather than a stack trace.

**Blocked by:** 04 (Diff against stored state)

**Status:** ready-for-agent

- [ ] `--format=json` prints exactly one compact line with the specified keys in order, one entry per data row, and no extra keys
- [ ] All eight reason codes are reachable and asserted by the contract test
- [ ] `--format=text` reports the same classifications in readable form, with details for rejected rows and warnings for partial names
- [ ] Exit codes: `0` completed (rejections are data, not failure), `1` file or database error, `2` invalid arguments with usage on stderr
- [ ] Invalid arguments, a missing file, an unreadable file, malformed CSV and an unreachable database each fail cleanly with no stack trace
- [ ] Both reviewer commands succeed against an empty database
