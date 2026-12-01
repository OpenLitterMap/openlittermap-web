# 2026-12-01

## Session — Stop fake account signups (v5.13.2)

- Require a server-verified reCAPTCHA v2 token on signup (`/api/auth/register` and `/api/register`): on by default in production, off elsewhere, `SIGNUP_CAPTCHA=true|false` overrides. — v5.13.2
- The signup page draws the widget from the server's site key and shows a message when it cannot load. — v5.13.2
- Privacy policy names Google reCAPTCHA on the sign-up page. — v5.13.2
