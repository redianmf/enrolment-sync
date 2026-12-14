# 08: HTTP apply surface

**What to build:** Applying through HTTP is possible only for a preview of the file that is still available. The apply runs the same classification again inside the locked transaction, returns what was created, updated, deleted and rejected, and refuses cleanly when the preview is missing, expired or belongs to a different file.

**Blocked by:** 05 (Apply: transaction, lock, reconcile), 07 (HTTP preview surface)

**Status:** ready-for-agent

- [ ] Apply succeeds only when the preview exists and its recorded file hash matches the uploaded file
- [ ] The result reports created, updated, deleted and rejected counts
- [ ] A missing or expired preview returns a clear "gone" response, and a mismatched hash is refused — neither ever surfaces as a server error
- [ ] Apply recomputes the classification under the lock; corrupting or deleting the preview cache cannot change what is written
- [ ] Two applies submitted together produce one ordered outcome, not an error and not duplicated rows
