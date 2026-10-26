# 0003 — Phase 3 auth, profile and verification decisions

- **Status:** accepted (owner, 2026-10-23)
- **Context:** Phase 3 builds phone sign-in, the `/me` profile endpoints, ID verification and the public profile, the first API surface for the Flutter app. The owner approved the plan in `design/phase-3-plan.html`. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions

1. **Token lifetime.** The app signs in with a Sanctum personal access token that expires 90 days after it was last used (`last_used_at`, or `created_at` for a token never used), so active users stay signed in. `config('bayanihan.token_idle_days')` holds the 90. Tokens carry the prefix `bayn_` (`sanctum.token_prefix`) so secret scanners can spot a leaked token. Signing out (`DELETE /auth/token`) deletes only the current token.
2. **Suspended and closed accounts.** A suspended user can sign in read-only, to see the reason, their wallet and their history. Every profile change (`PATCH /me`, `POST /me/photo`, `PUT /me/skills`, `POST /me/verification`) returns `403 ACCOUNT_SUSPENDED`. Registering a push device, the GET endpoints and signing out stay open, so a suspended user still gets notices. A closed account cannot sign in (`403 ACCOUNT_CLOSED`); closing an account (Phase 8) revokes its tokens.
3. **OTP limits.** 3 codes per phone (spec), 5 per device (header `X-Device-Id`) and 20 per IP each hour, plus a 60-second wait before a resend to the same phone. The values live in the `limits` setting, so the owner can tune them.

## Defaults for the open questions

The owner approved the plan ("all goods") with its recommended defaults:

1. **Tier 1 needs all four fields:** display name, photo, barangay and bio (spec §2).
2. **The tier never drops.** Once set, a required profile field can't be blanked (`422`), so tier 1 is never lost through the profile endpoints.
3. **Underage IDs are rejected automatically.** `VerificationService::approve()` checks the birth date from the ID; a user under 18 on the review date gets `rejected` with reason `underage` instead of tier 2. The call does not throw.

## How it works

### Sign-in

- `POST /auth/otp/request` always answers `202 {"data": {"expires_in": 300, "resend_in": 60}}` with an identical body, so callers can't tell which phones have accounts. For a closed, soft-deleted or platform phone nothing is stored or sent.
- Phones are Philippine mobile numbers only. `09171234567`, `9171234567`, `639171234567` and `+639171234567` all become `+639171234567` (`App\Support\PhoneNumber`, no package). Anything else is `422`.
- The code is 6 digits, stored hashed (`otp_codes.code_hash`), valid for 5 minutes. Only the latest code for a phone is checked. A wrong code counts an attempt and returns `422 OTP_INVALID` with `errors.attempts_left`; after 5 wrong attempts the code is locked (`429 OTP_LOCKED`), even for the right code. An expired code is `422 OTP_EXPIRED`, a used one `OTP_INVALID`.
- Rate limits (Laravel `RateLimiter`, limits read through `Settings::get('limits.*')`): request per phone, per device and per IP each hour plus the 60-second cooldown; verify 10 per phone and 30 per IP each hour (`otp_verify_per_phone_hour`, `otp_verify_per_ip_hour`), so nobody can guess codes across several issued codes. Every limit answers `429 TOO_MANY_REQUESTS` with `Retry-After`. Every verify attempt counts, valid or not, once the request passes validation.
- `POST /auth/otp/verify` returns `{token, is_new, user: Me}`. A new phone gets the user (tier 0, active, `phone_verified_at` set), its `user_stats` row and its wallet in one transaction; if any part fails nothing is created. The token is named after `device_name` (default `app`). The `{id}|` part Sanctum puts in front is stripped, so the app sees `bayn_…`; Sanctum still finds the token by its hash.
- The platform user can never sign in, whatever its status says.
- `last_active_at` is stamped on authenticated requests at most once every 5 minutes, without touching `updated_at`.

### OTP sender

- `App\Contracts\OtpSender::send(string $phone, string $code): void`, bound from `config('bayanihan.otp.driver')` (`OTP_DRIVER`, default `log`): `log` → `LogOtpSender` (writes the code to the app log), `fake` → `FakeOtpSender` (keeps codes in memory for tests). An unknown driver throws `InvalidArgumentException`.
- In production both drivers are refused with a `RuntimeException` when the sender is resolved, so a code can never reach production logs. The check runs at resolve time, not at boot, so the rest of the app (admin console, workers) still starts while the SMS driver (Semaphore, later) is being set up; the first code request fails with a 500 instead.

### Wallet

- `WalletService::openWallet(User): Wallet` creates the zero wallet and writes no ledger rows. It is idempotent: a second call returns the existing wallet. It is now the only code that creates wallets (golden rule 1). An optional `cashOutFrozen` flag applies only when the wallet is created; `PlatformUserSeeder` uses it to open the platform wallet frozen. `UserFactory` uses `openWallet()` too, so tests build users the same way sign-up does.

### Profile and files

- Profile photos go on the `public` disk under `users/{ulid}/` with a random 40-character name (jpg, png or webp, at most 5 MB); the old photo is deleted when it is replaced. `photo_url` is the public disk URL.
- ID and selfie images go on the new `private` disk (`storage/app/private`, no URL, private visibility; S3 later) under `verifications/{ulid}/`, at most 8 MB each. No response ever contains their paths. Phase 8 shows them to admins through short-lived signed URLs.
- Skill labels follow the user's language (`label_en` or `label_fil`). At most 5 skills, active categories only.
- Devices: at most 5 per user; registering a sixth drops the one seen least recently. An `fcm_token` registered to another user moves to the new user. The token is never echoed back.

### Verification

- `POST /me/verification` needs tier 1 (`403 TIER_TOO_LOW`), refuses a second submission while one is pending (`409 VERIFICATION_PENDING`) and a user who is tier 2 or has an approved check (`409 ALREADY_VERIFIED`). The user row is locked while this is checked, so two parallel submissions can't both be pending.
- `VerificationService::approve()` and `reject()` lock the verification row, re-read its status from the database (`409 VERIFICATION_NOT_PENDING` unless pending) and write an `admin_logs` row in the same transaction (golden rule 10). The log reason is "ID approved", "ID rejected: underage" or "ID rejected: {reason}"; the IP is the admin's request IP (`127.0.0.1` from the CLI). The admin screen that calls them is Phase 8.

### Errors

- New domain exceptions: `OtpInvalid` (422, `errors.attempts_left`), `OtpExpired` (422), `OtpLocked` (429), `AccountClosed`, `AccountSuspended`, `TierTooLow` (403), `VerificationPending`, `AlreadyVerified`, `VerificationNotPending` (409). `DomainException::errors()` (default `[]`) is rendered as the envelope's `errors`, still `{}` when empty.

### API docs

- Every Phase 3 endpoint carries Scribe annotations (`@group`, `@bodyParam`, `@response`, `@authenticated` or `@unauthenticated`); Scribe auth is enabled as a bearer token. `.scribe/` (intro, auth and the extracted endpoint YAML) is committed so doc changes show up in review; `.scribe/endpoints.cache` and the rendered output (`resources/views/scribe/`, `public/vendor/scribe/`) are gitignored and rebuilt with `php artisan scribe:generate` (part of the deploy). The Postman and OpenAPI files land in `storage/app/private/scribe/`, which is already ignored.

## Spec doc updates the owner must make

The exported files (`docs/spec.md`, `docs/database.md`) are not edited by hand. On the next edit of the spec doc, please change:

- **`limits` setting** (database.md, settings): add `"otp_per_phone_hour":3, "otp_per_device_hour":5, "otp_per_ip_hour":20, "otp_verify_per_phone_hour":10, "otp_verify_per_ip_hour":30`.
- **OTP rules** (spec §5, sign-up): "Rate limit: 3 OTPs per number, 5 per device and 20 per IP per hour, 60 seconds between resends; 10 verify attempts per number and 30 per IP per hour. A code locks after 5 wrong attempts; only the latest code is valid."
- **Sign-in lifetime** (spec, auth): "The app token expires 90 days after it was last used. Suspended users can sign in read-only; closed accounts cannot sign in."
- **Tier rules** (spec §2): "A required profile field can't be blanked once set, so tier 1 is never lost. An ID showing the user is under 18 is rejected with reason `underage`."
- **`otp_codes`** (database.md): the note "Only needed if the API sends its own SMS codes" can go; the API sends its own codes through `OtpSender`.
