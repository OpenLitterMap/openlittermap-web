# 2026-12-13

## Session 1

- Admin two-factor simplified to one level: the separate 15-minute re-confirmation is removed and the 12-hour code covers every admin action. An admin account still needs its code to change its own email or password or delete itself (`protectAdminAccount`). Tests and docs updated. (v5.13.6)
- Admin two-factor: recovery codes removed (console command, challenge endpoint, prompt, column, tests). A lost authenticator is replaced by re-running `olm:2fa:enroll`. (v5.13.6)
