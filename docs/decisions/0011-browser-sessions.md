# 0011 — Browser sessions for the PWA (run I1)

- **Status:** accepted (owner, 2026-11-27: plan approved in `design/i1-plan.html` with every recommended default Q1–Q7)
- **Context:** The front end is a PWA at `app.<domain>` calling the API at `api.<domain>` (decision 0012 #4 in `bayanihan-app`: no bearer token in browser storage). Before this run the API took bearer tokens only, allowed every CORS origin without credentials, and kept one session cookie for the admin console. This record covers `bayanihan-app` `docs/api-gaps.md` P1 (cookie sign-in), P2 (a readable 429 retry time) and P3 (address limits behind the proxy and carrier NAT).

## Owner decisions (Q1–Q7, recommended defaults accepted)

1. **Q1 Session length.** A signed-in web app session ends after 30 days without a request (`APP_SESSION_LIFETIME`, minutes). Before sign-in, and again after sign-out, it lasts 120 minutes (`APP_SESSION_GUEST_LIFETIME`), so cookieless requests can't each leave a 30-day session in Redis. The console keeps 120 minutes and its 30-minute idle sign-out.
2. **Q2 CSRF token.** `GET /api/v1/auth/csrf` returns `{"data":{"csrf_token":"..."}}`; the app keeps it in memory and sends `X-CSRF-TOKEN` on every write. No `XSRF-TOKEN` cookie is written for the app, and Sanctum's `/sanctum/csrf-cookie` route is off: both would share a cookie name with the console on the API host. `Sec-Fetch-Site` never replaces the token, and the check runs in tests too (`ValidateApiCsrfToken`).
3. **Q3 Tokens.** `POST /auth/otp/verify` starts a session when the request comes from a `FRONTEND_URLS` origin (Sanctum's stateful check on `Origin`/`Referer`) and answers `{is_new, csrf_token, user}` with no token. Every other caller (API docs "try it", tests, curl, a future native wrapper) gets a token exactly as before. The API host is not a stateful host.
4. **Q4 Carrier NAT.** `health` is 300 a minute per address group (IPv4 as is, IPv6 by /64), a loosening from 60 per address. OTP per-address limits stay at 20 codes and 30 tries an hour but log `otp.ip_cap_tripped` once per group an hour (the group as a keyed hash), so they can be raised in Settings at the pilot.
5. **Q5 Chat limit name.** Chat 429s carry `errors.limit`: `chat_text` or `chat_photo`.
6. **Q6 Local origins.** `FRONTEND_URLS=http://app.bayanihan.test,http://localhost:5173` (Herd and Vite).
7. **Q7 Domain.** Still open. Production refuses to boot unless every `FRONTEND_URLS` entry is an `https://` origin with no path, not an IP, `localhost` or `.test` host, not the API host, and on the API host's parent domain. An unset `FRONTEND_URLS` falls back to the local origins only on local and testing; anywhere else it means no frontend.

## How it works

- **Two cookies.** `UseAppSession` runs first in the `api` group: for a frontend request it switches the session cookie to `bayanihan_app_session` and the app lifetime, rebuilds the session store (the manager caches it, and the store and handler keep the name and minutes they were built with), then restores the console's settings after the response. Both cookies are host-only on the API host, HttpOnly, SameSite=Lax, Secure in production. The app and API hosts are the same site, so the browser sends the API cookie on `fetch(..., {credentials: 'include'})`; nothing is widened to the parent domain.
- **No crossing.** The API's Sanctum guard checks the `web` guard only, so a console (`admin` guard) session is not accepted on the API, and the console never reads the app cookie.
- **Lifetime by state.** `UseAppSession` builds the session handler for 30 days (so a signed-in session idle for weeks can be read) but leaves the cookie at the guest lifetime. `ValidateApiCsrfToken` runs on every app request after the session is read and before it is saved, a CSRF refusal included, and settles it there: 30 days when signed in, otherwise a handler and cookie for 120 minutes. A path that skips that step therefore saves a guest cookie, never a 30-day one.
- **Sign out everywhere.** Sessions are in Redis and can't be listed by user, so `users.session_version` is stored in the session at sign-in and compared on every session request (`EnsureAppSessionCurrent`, Sanctum's `authenticate_session` slot). `POST /auth/tokens/revoke-all` deletes devices and tokens and bumps it in one transaction. Sanctum's own `AuthenticateSession` is not used: app users have no password hash.
- **Transient token.** On a session Sanctum hands the user a `TransientToken`, which has no `delete()` or `getKey()`. Sign-out, revoke-all, `RejectClosedAccount` and device registration branch on `PersonalAccessToken`; a closed account on a session gets 403 `ACCOUNT_CLOSED` once and the session is ended.
- **One origin list.** `FRONTEND_URLS` drives CORS `allowed_origins` (exact, with credentials), `sanctum.stateful` (host[:port]) and Reverb's `allowed_origins` (host) unless `REVERB_ALLOWED_ORIGINS` is set; production refuses `*` there.
- **429 contract.** Every 429 on `/api` has an integer `Retry-After` of at least 1 and the same number in `errors.retry_after`, set in one place (`ApiExceptionRenderer`). CORS exposes `Retry-After`, `X-RateLimit-Limit` and `X-RateLimit-Remaining`.
- **CSRF endpoint limit.** `GET /auth/csrf` has the `auth-csrf` limiter, 120 a minute per address group. From an origin that is not a frontend it answers 403 `NOT_A_WEB_APP_ORIGIN`.
- **Stale session.** A 401 on a session (signed out elsewhere, idle too long, `session_version` moved on) means the session and its CSRF token are gone: call `GET /auth/csrf` again before signing in.
- **No push devices from the web app.** `POST /me/devices` on a session answers 403 `WEB_PUSH_NOT_AVAILABLE`: web push is "coming soon" in the app, and a device not tied to a token would survive the session's sign-out.

## Clients

The PWA is the only client in V1. Token sign-in stays for the API docs, tests and tooling. Reverb refuses sockets that send no `Origin` on purpose: native apps are Not in V1, and private channels are still gated by `POST /api/broadcasting/auth`.

## Production requirements

- `SESSION_DRIVER=redis`. The database and file drivers collect garbage using the console's 120-minute lifetime and would end 30-day app sessions early. Sessions should get their own Redis connection or database with `maxmemory-policy volatile-ttl` (`docs/ops.md`).
- `SESSION_DOMAIN` empty: both cookies stay host-only on the API host.
- `APP_SESSION_COOKIE` starts with `__Host-` (e.g. `__Host-bayanihan_app_session`): the browser then refuses the cookie unless it is Secure, host-only and on `/`, so a sibling subdomain can't plant one. Locally the name has no prefix, because `__Host-` needs Secure and local runs over http. The console cookie keeps its name for now: renaming it signs every staff member out; it can move to `__Host-` later.
- `APP_URL` is a subdomain (at least three labels, and not directly under a second-level suffix such as `com.ph`), so its parent domain is the site the app shares.
- `REVERB_ALLOWED_ORIGINS`, if set, lists only `FRONTEND_URLS` hosts.

## Later

- Closing an account from the console (no close service exists yet) should bump `session_version` and delete the user's tokens and devices in the same transaction. Until then a closed account's session is ended on its next request by `RejectClosedAccount` (403 `ACCOUNT_CLOSED`, then 401).

## Risks kept in view

- **Same site.** An app on another site (e.g. `*.pages.dev`) can't use the host-only API cookie (Safari blocks it as third-party); the production guard refuses it, so a Cloudflare Pages fallback needs a custom subdomain.
- **Proxy chain.** If Cloudflare proxies the API later, `TRUSTED_PROXIES` must list its ranges or every user shares one address again (`docs/ops.md`).
- **Two response shapes** for `otp/verify`, by caller; both are in the API docs.
