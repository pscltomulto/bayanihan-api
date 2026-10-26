# 0003 — Phase 3 auth, profile and verification decisions

- **Status:** accepted (owner, 2026-10-23; security review decisions 2026-10-26; lead decision on refused requests, fix round 2)
- **Context:** Phase 3 builds phone sign-in, the `/me` profile endpoints, ID verification and the public profile, the first API surface for the Flutter app. The owner approved the plan in `design/phase-3-plan.html`. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions

1. **Token lifetime.** The app signs in with a Sanctum personal access token that expires 90 days after it was last used (`last_used_at`, or `created_at` for a token never used), so active users stay signed in. `config('bayanihan.token_idle_days')` holds the 90. Tokens carry the prefix `bayn_` (`sanctum.token_prefix`) so secret scanners can spot a leaked token. Signing out (`DELETE /auth/token`) deletes only the current token.
2. **Suspended and closed accounts.** A suspended user can sign in read-only, to see the reason, their wallet and their history. Every profile change (`PATCH /me`, `POST /me/photo`, `PUT /me/skills`, `POST /me/verification`) returns `403 ACCOUNT_SUSPENDED`. Registering a push device, the GET endpoints and signing out stay open, so a suspended user still gets notices. A closed account cannot sign in (`403 ACCOUNT_CLOSED`); closing an account (Phase 8) revokes its tokens.
3. **OTP limits.** 3 codes per phone (spec), 5 per device (header `X-Device-Id`) and 20 per IP each hour, plus a 60-second wait before a resend to the same phone. The values live in the `limits` setting, so the owner can tune them.

### Security review decisions (owner, 2026-10-26)

4. **Recycled SIMs.** Philippine numbers are reassigned, so whoever gets an old SIM can sign in to the old account.
   - Every successful sign-in of an existing user (`is_new` false) sends that user a database notification `new_sign_in` (`App\Notifications\NewSignIn`, database channel only; FCM in Phase 6). Its data is `{kind, title, body}`; the body names only the token (`device_name`), never the IP or device id.
   - `POST /auth/tokens/revoke-all` (`api.v1.auth.tokens.revoke-all`) deletes every token of the account, including the current one, and returns 204.
   - **Phase 9 rule:** an account idle for 90 days or more that holds points or is tier 2 must re-verify its ID before its first cash-out.
5. **SMS abuse.** Global caps on codes sent: `limits.otp_global_hour` 300 and `limits.otp_global_day` 2000. Past a cap the request gets `429` and the app logs one `otp.global_cap_tripped` warning per window (cap name, limit, retry time; never a phone or code). **Before a real SMS driver is enabled (Phase 9/10), the app must require Play Integrity attestation** on `POST /auth/otp/request`.

## Defaults for the open questions

The owner approved the plan ("all goods") with its recommended defaults:

1. **Tier 1 needs all four fields:** display name, photo, barangay and bio (spec §2).
2. **The tier never drops.** Once set, a required profile field can't be blanked (`422`), so tier 1 is never lost through the profile endpoints.
3. **Underage IDs are rejected automatically.** `VerificationService::approve()` checks the birth date from the ID; a user under 18 on the review date gets `rejected` with reason `underage` instead of tier 2. The call does not throw.

## How it works

### Sign-in

- `POST /auth/otp/request` always answers `202 {"data": {"expires_in": 300, "resend_in": 60}}` with an identical body, so callers can't tell which phones have accounts. For a closed, soft-deleted or platform phone nothing is stored or sent, but the code is still hashed so the response takes as long as for any other phone.
- Phones are Philippine mobile numbers only. `09171234567`, `9171234567`, `639171234567` and `+639171234567` all become `+639171234567` (`App\Support\PhoneNumber`, no package). Anything else is `422`.
- The code is 6 digits, stored hashed (`otp_codes.code_hash`), valid for 5 minutes. Only the latest code for a phone is checked. A wrong code against a live code counts an attempt and returns `422 OTP_INVALID` with `errors.attempts_left`; no code or a used code is `OTP_INVALID` with `errors: {}`. After 5 wrong attempts the code is locked (`429 OTP_LOCKED`, `Retry-After` = seconds left on that code, at least 1), even for the right code. An expired code is `422 OTP_EXPIRED`.
- Rate limits (Laravel `RateLimiter`, limits read through `Settings::get('limits.*')`). Every limit answers `429 TOO_MANY_REQUESTS` with `Retry-After`.
  - Request: the 60-second cooldown, then per phone, per device and per IP each hour, then the global hourly and daily caps. Each key is incremented and then compared, stopping at the first key over its limit (atomic in the cache store, so parallel requests can't all slip past one check; `tests/Concurrency/OtpConcurrencyTest.php` races 12 processes).
  - **A refused request counts (lead decision, fix round 2).** It keeps the hits it made on the limits it passed; the limits after the one that refused it are not touched. Taking the hits back raced with other requests' hits in Laravel's `RateLimiter::increment` (its non-atomic `put(1)` fix-up) and made the concurrency test flaky; the reviewer found no over-admission without it. This supersedes the round 1 rule that refused requests count toward no limit.
  - Verify: 30 per IP each hour counts every attempt. Per phone only a wrong guess against a live code counts: 10 per hour (`otp_verify_per_phone_hour`) and 20 per day (`otp_verify_fail_per_phone_day`), so nobody can guess codes across several issued codes. Attempts with no code, a used, locked or expired code don't count toward the phone, so nobody can lock a phone out without a code to guess.
  - IP keys use the IPv4 address (also when written as an IPv4-mapped IPv6 address, `::ffff:a.b.c.d`), or the /64 of an IPv6 address (one subscriber's block).
  - The client IP is the TCP peer unless it is a trusted proxy (`TRUSTED_PROXIES`, comma-separated, empty = trust none), so `X-Forwarded-For` can't fake it.
- `POST /auth/otp/verify` returns `{token, is_new, user: Me}`. A new phone gets the user (tier 0, active, `phone_verified_at` set), its `user_stats` row and its wallet in one transaction; if any part fails nothing is created. The token is named after `device_name` (default `app`): letters, numbers, spaces and `. _ ( ) -`, at most 40 characters. The `new_sign_in` body is fixed text followed by the name as a quoted label (`Device: "…"`). The `{id}|` part Sanctum puts in front is stripped, so the app sees `bayn_…`; Sanctum still finds the token by its hash. A user keeps at most 10 tokens: a new sign-in deletes the least recently used. The sign-in transaction retries deadlocks (3 attempts).
- `last_used_at` is written at most once a minute (`App\Models\PersonalAccessToken`), which is plenty for the 90-day idle expiry. `PruneIdleTokens` runs daily and deletes tokens idle longer than `token_idle_days`.
- Every authenticated route refuses a closed account with `403 ACCOUNT_CLOSED` and deletes the token it used (`RejectClosedAccount`); a soft-deleted user's token no longer authenticates.
- The platform user can never sign in, whatever its status says.
- `last_active_at` is stamped on authenticated requests at most once every 5 minutes, without touching `updated_at`.

### OTP sender

- The SMS is queued: every accepted request dispatches `App\Jobs\SendOtpCode`, also for a phone that may not sign in, so both paths look the same. The job re-checks `maySignIn` and sends nothing then. Its payload is encrypted (`ShouldBeEncrypted`) on the queue and in `failed_jobs`, the code parameter is `#[SensitiveParameter]`, and a failed send is rethrown with the code removed.
- The job runs on its own `otp` queue, which Horizon takes before `default` (`config/horizon.php`, wait alert after 10 s). A worker started without Horizon must listen on both: `php artisan queue:work --queue=otp,default`. Tests use the sync queue.
- It expires with its code: `retryUntil()` is the code's `expires_at` (passed in by `OtpService`), and `handle()` also sends nothing once the code expired, so a backlog never delivers a dead code. Because Laravel ignores `$tries` when `retryUntil()` is set, `$maxExceptions = 1` stops a failed send from being repeated (the gateway may have sent it); the user can ask again after 60 seconds.
- `App\Contracts\OtpSender::send(string $phone, string $code): void`, bound from `config('bayanihan.otp.driver')` (`OTP_DRIVER`, default `log`): `log` → `LogOtpSender` (writes the code to the app log), `fake` → `FakeOtpSender` (keeps codes in memory for tests). An unknown driver throws `InvalidArgumentException`.
- In production both drivers are refused with a `RuntimeException` when the sender is resolved, so a code can never reach production logs. The check runs at resolve time, not at boot, so the rest of the app (admin console, workers) still starts while the SMS driver (Semaphore, later) is being set up; the first code request fails with a 500 instead.

### Wallet

- `WalletService::openWallet(User): Wallet` creates the zero wallet and writes no ledger rows. It is idempotent: a second call returns the existing wallet. It is now the only code that creates wallets (golden rule 1). An optional `cashOutFrozen` flag applies only when the wallet is created; `PlatformUserSeeder` uses it to open the platform wallet frozen. `UserFactory` uses `openWallet()` too, so tests build users the same way sign-up does.

### Profile and files

- Every uploaded image is re-encoded (`App\Support\JpegImage`), inside the default 128M `memory_limit` (no raise):
  - `getimagesize` reads the type and dimensions from the header first. Caps per format, because GD holds a decoded JPEG at about 4 bytes per pixel and a PNG or WebP at about 8: JPEG 16 MP, PNG and WebP 8 MP. Any other type, anything over its cap, or a file GD can't decode is `422` on the field.
  - GD decodes from the file, resamples to the target size, frees the source, and only then applies the EXIF orientation (all 8, mirrored ones included) to the small copy. It saves a JPEG at quality 85 with no metadata, so EXIF GPS never reaches storage.
  - Measured peaks with the framework booted (`tests/Feature/Api/V1/Me/ImageMemoryTest.php` runs each in a child process at `-d memory_limit=128M` and requires 16 MB of headroom): 16 MP square JPEG to 2048 px ~102 MB, 16 MP orientation-6 JPEG to 2048 px ~98 MB, 8 MP PNG ~79 MB, 8 MP WebP ~64 MB.
  - Profile photo uploads are limited to 10 per user per hour. `composer.json` requires `ext-gd` and `ext-exif`.
- Profile photos (jpg, png or webp upload, at most 5 MB) are scaled to at most 1024 px and stored on the `public` disk as `users/{ulid}/{40 random characters}.jpg`; the old photo is deleted when it is replaced. `photo_url` is the public disk URL.
- ID and selfie images (at most 8 MB each) are scaled to at most 2048 px, so IDs stay readable, and stored on the `private` disk (its own root `storage/app/verifications`, apart from the served `local` disk; no URL, private visibility; S3 later) under `verifications/{ulid}/`. No response ever contains their paths. Phase 8 shows them to admins through short-lived signed URLs.
- Skill labels follow the user's language (`label_en` or `label_fil`). At most 5 skills, active categories only.
- Devices: at most 5 per user; registering a sixth drops the one seen least recently. A device records the access token it was registered with (`devices.personal_access_token_id`, ON DELETE CASCADE, the one foreign key that is not RESTRICT), so the device goes with its token however the token goes: sign-out, the idle prune, the 10-token cap or a closed account. Revoke-all deletes every device of the user, also those registered before this column, so no notice reaches a phone that is no longer theirs. An `fcm_token` registered to another user moves to the new user; a registration that loses a race on the same token retries once. The token is never echoed back.

### Verification

- `POST /me/verification` needs tier 1 (`403 TIER_TOO_LOW`), refuses a second submission while one is pending (`409 VERIFICATION_PENDING`) and a user who is tier 2 or has an approved check (`409 ALREADY_VERIFIED`). The user row is locked while this is checked, so two parallel submissions can't both be pending. At most 3 submissions per user per day (`429`).
- `VerificationService::approve()` and `reject()` lock the verification row, re-read its status from the database (`409 VERIFICATION_NOT_PENDING` unless pending) and write an `admin_logs` row in the same transaction (golden rule 10). The log reason is "ID approved", "ID rejected: underage" or "ID rejected: {reason}"; the IP is the admin's request IP (`127.0.0.1` from the CLI). The admin screen that calls them is Phase 8.
- `approve()` takes the birth date strictly as `Y-m-d` (`InvalidArgumentException` otherwise, nothing written) and counts the 18th birthday on today's date in Manila (`app.display_timezone`). A closed or soft-deleted account is not approved: the check is rejected with reason `other` and the log reason "ID rejected: other (account closed)".

### Errors

- New domain exceptions: `OtpInvalid` (422, `errors.attempts_left` for a wrong guess), `OtpExpired` (422), `OtpLocked` (429, `Retry-After`), `AccountClosed`, `AccountSuspended`, `TierTooLow` (403), `VerificationPending`, `AlreadyVerified`, `VerificationNotPending` (409). `DomainException::errors()` (default `[]`) is rendered as the envelope's `errors`, still `{}` when empty, and `DomainException::headers()` (default `[]`) as response headers.

### API docs

- Every Phase 3 endpoint carries Scribe annotations (`@group`, `@bodyParam`, `@response`, `@authenticated` or `@unauthenticated`); Scribe auth is enabled as a bearer token. `.scribe/` (intro, auth and the extracted endpoint YAML) is committed so doc changes show up in review; `.scribe/endpoints.cache` and the rendered output (`resources/views/scribe/`, `public/vendor/scribe/`) are gitignored and rebuilt with `php artisan scribe:generate` (part of the deploy). The Postman and OpenAPI files land in `storage/app/private/scribe/`, which is already ignored. In production the `/docs` routes are off unless `SCRIBE_ADD_ROUTES=true`.

### Operations

- **Alerts:** alert on queue wait (Horizon `LongWaitDetected`; `redis:otp` at 10 s, `redis:default` at 60 s) and on failed jobs, since a stuck or failing `otp` queue means nobody can sign in.
- **PHP upload limits:** `upload_max_filesize` at least `8M` (one ID image) and `post_max_size` at least `20M` (an ID image, a selfie and the form).
- **PHP-FPM:** size `pm.max_children` for about 230 MB of RSS per worker in the worst case (an image request: up to ~102 MB of PHP heap inside the 128M `memory_limit`, plus the upload, libjpeg/libpng buffers and the worker's own footprint), so a burst of uploads can't exhaust the server's memory.

## Spec doc updates the owner must make

The exported files (`docs/spec.md`, `docs/database.md`) are not edited by hand. On the next edit of the spec doc, please change:

- **`limits` setting** (database.md, settings): add `"otp_per_phone_hour":3, "otp_per_device_hour":5, "otp_per_ip_hour":20, "otp_verify_per_phone_hour":10, "otp_verify_per_ip_hour":30, "otp_verify_fail_per_phone_day":20, "otp_global_hour":300, "otp_global_day":2000`.
- **OTP rules** (spec §5, sign-up): "Rate limit: 3 OTPs per number, 5 per device and 20 per IP per hour, 60 seconds between resends; 30 verify attempts per IP per hour, and 10 failed verifies per number per hour (20 per day). At most 300 codes per hour and 2,000 per day in total. A code locks after 5 wrong attempts; only the latest code is valid. Play Integrity attestation is required before a real SMS gateway is enabled."
- **Sign-in lifetime** (spec, auth): "The app token expires 90 days after it was last used; at most 10 signed-in devices. Each sign-in of an existing account sends a 'New sign-in' notice, and the user can sign out of all devices. Suspended users can sign in read-only; closed accounts cannot sign in."
- **Cash-out** (spec §3, Phase 9): "An account idle for 90 days or more that holds points or is tier 2 must re-verify its ID before its first cash-out."
- **Tier rules** (spec §2): "A required profile field can't be blanked once set, so tier 1 is never lost. An ID showing the user is under 18 on the review date (Manila) is rejected with reason `underage`."
- **Notification kinds** (database.md, notifications): add `new_sign_in`.
- **`otp_codes`** (database.md): the note "Only needed if the API sends its own SMS codes" can go; the API sends its own codes through `OtpSender`.
