# 2026-12-13

## Session 1

- Admin two-factor simplified to one level: the separate 15-minute re-confirmation is removed and the 12-hour code covers every admin action. An admin account still needs its code to change its own email or password or delete itself (`protectAdminAccount`). Tests and docs updated. (v5.13.6)
- Admin two-factor: recovery codes removed (console command, challenge endpoint, prompt, column, tests). A lost authenticator is replaced by re-running `olm:2fa:enroll`. (v5.13.6)
- Admin approval: the "photo has no country" guard is removed from single approve, edit-and-approve and Approve All, with its two tests. Upload refuses a photo with no country, so the case cannot occur. (v5.13.6)
- Tests added: pending totals per country for the queue filter, the `role_required` refusal code, and declining to replace an authenticator in `olm:2fa:enroll`. (v5.13.6)
- Removed the unused `AdminController::getUserCount()` (no route, no caller, its view no longer exists) and its two imports. (v5.13.6)
- `Photo::scopeOnlyFromUsersThatAllowTagging()` restored as its own scope and called from `scopeAwaitingAdminReview()`; the queue's SQL is unchanged. Test added. (v5.13.6)
- `User::flagUsernameForReview()` removed; both settings handlers set `username_flagged` before the save again. `AuthServiceProvider`: confirmed the old websockets dashboard gate had no user (Reverb has no dashboard). (v5.13.6)
- `AdminTwoFactor.md` and `AdminUsersPanel.md` rewritten as short current-state docs (the proposal and review history are gone). Impersonation banner no longer says "read only". (v5.13.6)
