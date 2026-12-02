# 0012 — Reference lists and recorded consent (run I1b)

Status: accepted (owner, 2026-12-01, all recommended defaults Q1–Q10 on `design/i1b-plan.html`).

Context: the PWA's sign-up screens (app run I4, gaps P4 and P5) need the barangay and category pickers from the server, and the "Before you start" and ID consent screens need somewhere to record what the user agreed to. The Data Privacy Act checklist in spec §9 asks for a privacy notice and consent for the ID and selfie.

## Reference lists

1. **Signed-in only (Q1).** `GET /api/v1/barangays` and `GET /api/v1/categories` sit in the authenticated read group behind `throttle:api-reads` (120/min per user). Every screen that uses them is behind sign-in, the labels follow `users.language`, and there is no anonymous surface to rate-limit by address. Suspended users can read them; closed accounts get 403 `ACCOUNT_CLOSED`.
2. **Whole list, not paginated (Q2).** Each answers `{"data": [...]}` with every active row (30 barangays, 9 categories). This is a deliberate exception to the cursor-pagination rule for small reference lists (up to about 100 rows); a list that can grow without bound still paginates.
3. **Shape.** Barangays `{key, name}` ordered by name (the same shape as `MeResource.barangay`). Categories `{key, label, icon}` ordered by `sort` then `key`, with one `label` in the user's language (Q10), the same wording as skills on `/me`. Never `id`, `center`, `radius_m`, `active` or `municipality`. Every listed key is accepted by `PATCH /me`, `PUT /me/skills`, `POST /tasks` and the feed filters (contract test).
4. **Caching (Q3).** `Cache-Control: private, no-cache` and a weak `ETag` over the response body, so it changes with the user's language and with any console edit; a matching `If-None-Match` answers 304 with no body. CORS allows `If-None-Match` and exposes `ETag`. No server cache: two small indexed queries.
5. **Keys are unique per municipality only.** V1 has one municipality (`dumaguete`). A second one needs municipality-scoped keys in all four validators.
6. A deactivated barangay stays on a profile: `/me` keeps showing it while the list leaves it out, so the app must show the current value even when it is not in the list.

## Consent

7. **One insert-only `consents` table (Q4)**, not columns on `users`: `kind` (`terms`, `privacy`, `id_images`), `version`, `verification_id` (for `id_images`), `ip`, `user_agent` (cut to 255), `accepted_at`. Every acceptance is a new row, so the history of versions stays as evidence. Rows are never updated or deleted (`InsertOnly`, like the ledger) and only `ConsentService` writes them (source scan). Address and user agent are evidence only: never in the API or on the console. They are kept for the life of the account; the retention period is a lawyer question and a follow-up (no purge job yet).
8. **Versions live in code config (Q5)**: `config/bayanihan.php` `legal.terms_version`, `legal.privacy_version`, `legal.id_consent_version`, all `2026-12-01` today. A new text ships with an app release, so a bump is a commit in the same release as the new text, not an owner setting (which could change the version without new text). The client sends the version it showed; the server accepts only the current one (422 otherwise, "reload the text") and records time, address and user agent itself.
9. **`POST /api/v1/me/consents` `{terms_version, privacy_version}`** records the missing current kinds under a lock on the user row and answers the profile; repeating it adds nothing. It sits in the read group (a suspended user can accept) behind `throttle:profile-writes`; a web session still needs `X-CSRF-TOKEN`.
10. **`/me` says what is needed.** `MeResource.consent = {required, terms_version, privacy_version, accepted_at}`: the current versions, `required` until both are accepted, and `accepted_at` the time they were (null while required). `otp/verify` returns it inside `user`. The app shows "Before you start" on `user.consent.required`, not on `is_new`: someone who tapped "Not now" signs in again with `is_new: false`, and a version bump asks everyone again.
11. **Gate (Q6).** `EnsureConsentCurrent` runs after `EnsureUserIsActive` on the whole write group: without the current acceptance every write answers 403 `CONSENT_REQUIRED` ("Accept the Terms of Service and Privacy notice to continue."). Suspension is checked first, so a suspended user without consent sees `ACCOUNT_SUSPENDED`. Reads, sign-out, `POST /me/consents` and the other read-group POSTs (devices, notification and chat read marks) stay open. A route sweep fails any non-GET authenticated route that skips the gate without being named.
12. **Decline (Q7)** records nothing; the app signs out. The phone-only tier-0 account stays and is asked again at the next sign-in. Purging never-consented accounts is a follow-up.
13. **ID consent (Q8).** `POST /me/verification` requires `id_consent_version` equal to the current version (422 `errors.id_consent_version`, checked before any file is stored). `VerificationService::submit` writes the `id_images` row with the new `verification_id` inside its transaction, so a refused or failed check keeps no row. Every submission, a resubmission too, records its own row.
14. **Console (Q9).** The user page shows "Terms v… and Privacy v… accepted <time>" (or "Not accepted", and a note when the accepted versions are older than the current ones); the ID review shows "ID consent v… given <time>" (or "Not recorded" for checks from before this run). Every staff role sees them; no admin action and no audit row.

## Notes

- `MeResource.can_post` does not look at consent; a user who still has to accept gets `CONSENT_REQUIRED` on `POST /tasks`. The app should handle `consent.required` before any write screen.
- The app's consent copy says the images are "deleted after the review"; they are deleted `timers.id_image_purge_days` (90) days after it. Wording item for the lawyer.
- Both privacy checklist rows for the new resources are in decision 0010 (its sweep test requires every API resource to be named there).
