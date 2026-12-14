# 10: MCP preview/apply gate

**What to build:** The import core exposed over stdio as two tools, so an agent must look before writing. Previewing a file issues a token tied to that file; applying requires a valid token for the same file and refuses otherwise.

**Blocked by:** 07 (HTTP preview surface), 08 (HTTP apply surface)

**Status:** ready-for-agent

- [ ] The server completes a standard handshake over stdio and lists both tools with their argument schemas
- [ ] Previewing a file returns the summary and a token bound to that file's hash and an expiry
- [ ] Applying without a token, with a token for a different file, with an expired token, or with a reused token is refused with a clear message
- [ ] Applying with a valid token performs the import and reports the same counts as the other surfaces
- [ ] A failure in one call does not terminate the server
