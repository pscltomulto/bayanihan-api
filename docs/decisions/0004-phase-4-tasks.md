# 0004 — Phase 4 tasks and locations decisions

- **Status:** accepted (owner, 2026-10-26: plan approved in `design/phase-4-plan.html` with every recommended default)
- **Context:** Phase 4 builds posting a task (points locked in escrow), task photos, the task page with the exact-pin gate, the feed, cancelling an open task, the poster's and worker's lists and a fee quote. Where the decisions below differ from `docs/spec.md` or `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Owner decisions (defaults for the open questions)

1. **Double-tap protection on posting.** `POST /tasks` requires an `Idempotency-Key` header (`[A-Za-z0-9_-]{8,64}`). It is stored in the new column `tasks.create_key` (VARCHAR(64) NULL, UNIQUE(`poster_id`, `create_key`)), never serialized. The same key with the same title, points, category and deadline returns the existing task with `200` and writes nothing. The same key with any of those changed gives `409 IDEMPOTENCY_CONFLICT`.
2. **Cancelling twice.** A retried cancel of a task the poster already cancelled returns `200` with the cancelled task and writes nothing. A cancel of a task in any other non-open status (including one cancelled for another reason) gives `409 INVALID_TRANSITION`.
3. **Changing the barangay.** The optional `barangay` key is used only when that barangay is active and the pin lies within its `radius_m`; otherwise the nearest active barangay is used.
4. **Service area.** A pin farther than `radius_m` from every active barangay center gives `422 OUTSIDE_SERVICE_AREA`. The placeholder grid (centers about 1.33 km apart, radius 800 m) leaves gaps of up to about 140 m; the surveyed centers and radii must be loaded before launch.
5. **Deadline window in settings.** `limits.task_deadline_min_minutes` = 60 and `limits.task_deadline_max_days` = 30. A deadline outside the window is a `422 VALIDATION_FAILED` on `deadline_at`.
6. **Open-task limit.** Only `status = open` tasks that are not soft-deleted count toward `limits.max_open_tasks_per_user` (5), held ones included. The 6th gives `409 LIMIT_REACHED` with `errors {limit, max}`.
7. **Offer above the tier limit.** `422 POINTS_OVER_TIER_LIMIT` with `errors {points: [message], max}`. Below `limits.task_min` is a `422 VALIDATION_FAILED` on `points`. Tier 0 can't post (`403 TIER_TOO_LOW`).
8. **Keyword matching.** Whole words and phrases, case-insensitive, punctuation and repeated spaces ignored, words of all three lists (`en`, `fil`, `ceb`) whatever the poster's language, applied to title, description, landmark and address. A block word beats a review word: block gives `422 CONTENT_BLOCKED` with only the field names (never the word) and nothing is stored; review stores the task with `moderation = held`.
9. **Photos.** One photo per request through `POST /tasks/{ulid}/photos`, at most `limits.max_task_photos` (4) per task, while the task is open (held included). Public disk, re-encoded to at most 1,600 px with EXIF stripped, 5 MB upload limit, 30 uploads per user per hour. No delete endpoint in this phase.
10. **Who can open a task page.** Others see a task only while it is open and clean; otherwise `404`. The poster and the accepted worker always see it.
11. **Own tasks in the feed** are shown with `is_mine: true`.
12. **Feed defaults.** Radius 5 km when a location is sent; newest sort when none is sent. `radius_km` or `sort=nearest` without a location is a `422`.
13. **Location in the URL.** The feed stays a GET; in Phase 10 query strings are stripped from the access logs for `/api/v1/tasks`.
14. **Paging by distance.** A keyset cursor on (`distance_m`, `id`), 20 per page by default, at most 50. *Superseded in fix round 1: cursors are signed and keyed on `ulid`, see `PageCursor`.*
15. **Fee summary.** `GET /tasks/quote?points=` returns `{points, fee, worker_receives, available, max_points}` from `FeeCalculator`, read-only.
16. **Cancel stats.** Cancelling an open task with no worker does not increase `user_stats.tasks_cancelled`.
17. **Applications on cancel.** `applications_open = false`, `applications_closed_reason` stays null (the enum has no `cancelled` value).
18. **Text lengths.** Title 5–60 characters, description 20–1,000, landmark at most 120, address at most 200.
19. **Past-deadline tasks** (before the Phase 6 expiry job) are left out of the feed (`deadline_at > now`) and can still be cancelled by the poster for a full refund.
20. **Suspended poster's open tasks** stay as they are; Phase 8's suspend action decides.

## How it works

### Posting (`TaskService::create`)

- One `DB::transaction(..., 3)`. Lock order: the poster's `users` row, then the task row and the wallets inside `WalletService::lockForTask` (decision 0002). Locking the user row serializes a poster's parallel posts, so the open-task count and the balance can't both be read stale.
- Inside the transaction, in order: create-key replay or conflict, active and tier ≥ 1, points between `task_min` and the tier max, deadline window, open-task limit, moderation, fee (`FeeCalculator::taskFee`), barangay, approximate point, insert `tasks` (status open, version 0) and `task_locations`, then `WalletService::lockForTask`. Any domain exception aborts the whole transaction, so a refused post leaves no task, pin or ledger row.
- The approximate point is the pin moved `random_int(approx_offset_min_m, approx_offset_max_m)` metres at a `random_int(0, 359)` bearing. It is stored once and never recomputed.
- **The approximate point never shares a coordinate with the pin (lead decision, build).** A bearing near north, south, east or west keeps one coordinate almost equal to the pin's, so the public `approx_location` (served to 5 decimals) could show the pin's exact latitude or longitude. `Geo::approximate` draws distance and bearing again until both coordinates differ from the pin's by at least `Geo::MIN_AXIS_GAP_DEG` (0.0002°, about 22 m). With that gap the public value never equals the pin's at 4 or 5 decimals and never starts with its 4-decimal form. About a quarter of draws are redrawn at 100 m, fewer at 300 m; the excluded cross-shaped strip says nothing useful about the pin. An offset range too small to clear the gap (max under about 31 m) is a configuration error (`LogicException` after 100 draws). `tests/Unit/Support/GeoApproximateTest.php` proves the rule.
- Every value except the request fields comes from the server: fee, barangay, approximate point, status, moderation, poster, version and the create key (from the header).

### Fix round 1 decisions

- **The approximate point is fixed per poster and location, by anchor (owner, 2026-10-27; replaces the 2026-10-26 rule; security H1 and M-A).** A fresh random point per task let anyone average many tasks of one poster at one address and recover the pin.
  - A task whose public point was drawn for its own pin is an anchor (`tasks.approx_anchor`; the migration marks every existing task as one).
  - `TaskService::create` looks, under the poster lock, for the poster's nearest anchor (any status, soft-deleted included) whose exact pin is within 50 m (`TaskService::REUSE_RADIUS_M`) of the new pin. If there is one, its `approx_location` is reused unconditionally, and the new task is not an anchor. Otherwise a new point is drawn with `Geo::approximate`, and the task becomes an anchor.
  - Only anchors are matched, so reuse never chains: a run of 45 m hops gets a new point once it leaves the first anchor's 50 m. The public point is therefore 50–350 m from any pin that reuses it.
  - The round-1 rule redrew a reused point when the new pin came within `Geo::MIN_AXIS_GAP_DEG` of it on an axis. That redraw is gone: each redraw handed out another independent point near the same place, which is what averaging needs, and the chained reuse drifted. The axis-gap rule now applies only to a freshly drawn point against its own pin. A later pin that happens to share a coordinate with the anchor's point says nothing new: that point was drawn independently of the later pin's GPS jitter, and the poster's own pin is the only thing that moved.
  - Another poster at the same address gets an independent point.
- **Residual averaging is accepted (owner, 2026-10-27).** A poster whose pins for one place spread 50–150 m (GPS drift, moving the pin by hand) creates several anchors, and averaging their independent points narrows the place again. The reviewers measured the remaining error:

  | Anchors averaged | Error of the averaged point |
  |---|---|
  | 3.4 | about 100 m |
  | 9.4 | about 61 m |
  | 17 | about 46 m |

  That needs many tasks from one poster around one spot, and the result stays tens of metres off. Revisit in Phase 10 with real GPS data from the app.
- **The public circle is 350 m.** `approx_location.radius_m` is `location.approx_offset_max_m` + `TaskService::REUSE_RADIUS_M` (300 + 50). A reused point can be up to 350 m from the pin, so the circle the app draws always holds it.
- **`tasks.approx_anchor` is NOT NULL with no default** (migration `2026_10_27_100003`), so every insert must say whether its point was drawn for its own pin.
- **The barangay follows the anchor.** A valid explicit override (active, reaches the pin) wins. Otherwise the anchor's barangay is reused while it is active and its `radius_m` still reaches the new pin. Otherwise the nearest active barangay is used; it must reach the pin, or the post is refused as outside the service area. The barangay is resolved once (`BarangayLocator::nearestOrFail`).
- **Remaining trade-off (security L1).** The barangay is derived from the exact pin, not from the public point, so a task near a barangay boundary tells viewers which side the pin is on. That narrows the pin within the public 350 m circle by at most the barangay boundary. Reuse keeps the barangay stable across a poster's tasks at one place. Deriving it from the approximate point instead would put tasks in the wrong barangay and is not done.

- **Keyword filter: folding and two tiers (security M2, M-B, M-2, L-1, L-2; lead decision fix round 3).**
  - Folding: text and words are folded alike.
    - Invalid UTF-8 is refused (`InvalidArgumentException`, fail closed; a failed `preg_*` throws too).
    - NFKC (fullwidth, styled, circled and squared letters).
    - Apostrophes (U+0027, U+2019) removed ("it's" → "its").
    - Format characters and other invisible fillers removed: `\p{Cf}`, the Hangul fillers, U+034F, U+17B4–17B5, U+180B–180F, U+FE00–FE0F, U+1BCA0–1BCA3, U+E0000–E0FFF.
    - Accents removed (NFD, then `\p{Mn}` dropped).
    - Upper-case lookalikes mapped (`UPPER_CONFUSABLES`: Greek, Cyrillic, Armenian, Cherokee, Lisu, Coptic capitals; Cherokee small letters are upper-cased first).
    - Lower case, then lower-case lookalikes mapped (`CONFUSABLES`).
    - The tables are used instead of ICU because `Spoofchecker::getSkeleton` needs PHP 8.4 and `Transliterator` Any-Latin maps by sound (ѕ → z), not by shape.
  - Plain tier: the words of the folded text. A word or phrase found here gets its own action (block or review). Lookalikes, width, accents and invisible characters inside a word therefore still block.
  - Derived tier: forms that glue pieces of the text together. A match here only holds the task for review (`moderation = held`), never blocks, because the same gluing sometimes joins ordinary words. The forms are:
    - each space-separated chunk with its inner punctuation removed ("sha-bu");
    - runs of two or more single letters joined, in place, and as a run a word may sit anywhere inside ("s h a b u", "buy a s h a b u");
    - two neighbouring tokens joined ("sha bu", "shab u", "s habu"), unless one of them is a lone "a", "i" or "o", which are words in English, Filipino and Cebuano. So "put a new bulb" never reads "puta", "fix a hole" never reads "ahole", and "Kape o tubig" stays clean;
    - three neighbouring tokens joined when one is a single letter and neither end is a lone a/i/o ("sh a bu", "sh ab u");
    - a word mixing Latin with another script after folding.
  - Derived forms are matched as whole words, or for a phrase as the text with that one join made in place ("buy sha bu" matches "buy shabu"). They are never matched as substrings, except inside a run of single letters. "class" never matches "ass".
  - Accepted reviews: a lone letter other than a/i/o next to a word ("Plan B itch", "Silliman U gate") can be held when the joined form is a listed word.
  - Out of scope: digits for letters (leetspeak, "sh4bu") and repeated letters ("shaaabu").
  - `StoreTaskRequest` refuses (422) title, description, landmark or address that is not valid UTF-8, holds any format character (`\p{Cf}`) other than the zero-width joiner U+200D, or holds a Hangul filler (U+115F, U+1160, U+3164, U+FFA0). The joiner and the variation selector U+FE0F (a combining mark, not a format character) stay allowed (lead decision), so emoji sequences such as a family or the rainbow flag work. Subdivision flags built from tag characters are refused. The filter still removes all of these before matching. Allowed invisible characters are stored as sent; revisit if task text is ever passed to an LLM.
- **Rate limits (security M1).** `POST /tasks` and `POST /tasks/{ulid}/cancel` share one budget of 20 per user per hour (`task-writes`). Refused and blocked posts count too, so nobody can probe the word list. `GET /tasks/quote` allows 60 per user per minute (`task-quotes`). The feed (`GET /tasks`) allows 120 per user per minute (`feed`), and task photo uploads 30 per user per hour. Each limit answers `429 TOO_MANY_REQUESTS` with `Retry-After`.

- **Viewer locations are limited to the service area (code review).** The optional `lat`/`lng` of `GET /tasks` and `GET /tasks/{ulid}` must lie inside the box around every active barangay center plus 0.5° (about 55 km, `BarangayLocator::SERVICE_AREA_MARGIN_DEG`); otherwise `422` on `lat`. With no active barangay every location is refused. `Geo::boundingBox` also clamps to valid ranges: a circle that reaches a pole spans every longitude, and a box at the antimeridian is cut at ±180. Before this, a feed near a pole or the antimeridian built an invalid polygon and answered 500.

- **Smaller fixes (code review LOW, security L3).**
  - Replaying the `Idempotency-Key` of a soft-deleted task is a `409 IDEMPOTENCY_CONFLICT`. Before, it was a 500 from the unique index.
  - A category deactivated between validation and the transaction is a `422` on `category`.
  - The create-key lookup and the open-task count are locking reads under the poster lock.
  - `Geo::km` takes fractional metres and rounds once.
  - The cancel `UPDATE` guard throws `LogicException`, because under the row lock it can't fail.
  - `Geo::approximate` refuses `min > max`.
  - `BarangayLocator` uses the same earth radius as the feed.
  - Lists eager-load only task photos, in display order (`Task::taskPhotos`).
- **Image memory at 128M (security L6).** The test process runs at 512M (`phpunit.xml`). `ImageMemoryTest` therefore also feeds a 48 MP JPEG, a 24 MP PNG and a 24 MP WebP to a child process at `-d memory_limit=128M` and expects the pixel-cap refusal. With a cap removed, that child dies of memory exhaustion, which was checked by hand during the fix round.
- **API docs.** The show route keeps `@urlParam ulid`: Scribe names the last segment of `tasks/{task}` after the model's route key (`{ulid}`), while nested routes get `{task_ulid}`.

### Deferred (recorded, not built in Phase 4)

- **Photo moderation and purge (security L4), Phase 8.** Task photos are public with the listing and not moderated. Removing them when a task is cancelled or hidden belongs to the admin moderation work.
- **Access-log query strings (security L5), Phase 10.** `GET /tasks?lat=&lng=` puts the viewer's position in web server logs. Strip query strings from the access logs for `/api/v1/tasks` when the production server is set up.
- **Bulk barangay changes flush the service-area cache, Phase 8.** Only saving or deleting a `Barangay` model bumps the service-area cache version. The Phase 8 admin service and the barangay import runbook must call `BarangayLocator::flushServiceArea()` after a bulk write, next to the moderation flush below.
- **Leetspeak and repeated letters (out of scope).** The keyword filter does not map digits or symbols to letters ("sh4bu", "$habu") or collapse repeated letters ("shaaabu"). Both would glue or rewrite ordinary text ("5 baskets"), and the owner's review queue and reports catch what slips through.
- **Allowed invisible characters are stored as sent.** The zero-width joiner and variation selectors stay in the stored text for emoji. Revisit if task text is ever passed to an LLM or another system that could read them as instructions or hidden content.
- **Bulk word changes flush the cache (security L-3), Phase 8.** Only saving or deleting a `ModerationWord` model flushes the word cache. A bulk insert or update that bypasses the model (`DB::table`, `upsert`, a seeder) is not seen until the one-hour TTL runs out. The Phase 8 admin service that edits the word list must call `ModerationFilter::flush()` after its transaction commits.
- **Moderation residuals after fix round 3 (final review), accepted for now.**
  - Bypasses that reach clean: Latin letters with a stroke or hook that the look-alike table does not map ("shaƀu", "ʃhabu"); words split into three pieces of two or more letters ("ka nt ot"); a lone a/i/o split off a word ("Gag o ka"), which is the cost of keeping "put a" and "Kape o tubig" clean; glued or double-split forms of phrase entries ("putangina" when only "putang ina" is listed). Follow-up before Phase 8: send any word that still holds a Latin letter outside a–z after folding to review, and match phrase entries in their glued form. Until then the review queue and reports catch these, and list admins should add glued variants of phrases.
  - Held for review although harmless (review only, never blocked): "an US visa" (anus), "pen is" (penis), "re-glues" (whore), "sira ulo", "u lol", a backtick or U+02BC apostrophe ("It`s hit", "sisterʼs"), and Latin mixed with CJK or Greek ("iPhone用", "πr²"). Follow-up: strip U+0060, U+00B4 and U+02BC with the other apostrophes.
  - Plain whole-word matches that block ordinary food or fruit words ("tae", "leche flan", "buang-buang") are a word-list matter for Phase 8 curation, not a filter bug.
- **`radius_m` reads the current setting (final review L3), Phase 8.** The 350 m circle is computed from today's `approx_offset_max_m`. Before the admin console can change that setting, either store the radius per task or allow the setting only to grow.
- **Status-filtered `/me/jobs` plan (final review L6).** The EXPLAIN test covers the unfiltered list only; add a status-filtered case when convenient.
- **Replay check scope (by design).** A replayed `Idempotency-Key` is compared on title, points, category and deadline only. A retry that changes only the description or the pin returns the first task, because the key, not the payload, identifies the post.

- **List indexes end in `ulid` (fix round 2, code review M3).** Lists page on (`created_at`, `ulid`), so the `(status, moderation[, category_id | barangay_id], created_at)` indexes and `(poster_id, created_at)` gained `ulid` as their last column (migration `2026_10_27_100002`). `FeedQueryPlanTest` checks that the newest-first feed reads `tasks_status_moderation_created_at_ulid_index` without a filesort.

- **Smaller fixes, round 2.**
  - The service-area box is cached under a version stamp that a barangay save or delete bumps after commit (`BarangayLocator::flushServiceArea`), with a one-hour TTL.
  - The cursor MAC uses its own key, derived from `APP_KEY` with HKDF (`info` "bayanihan task cursor v1"), instead of `APP_KEY` itself.
  - `ModerationFilter::normalize` is private again; the bypass tests go through `check`.

- **Fix round 3, smaller items.**
  - `(worker_id, created_at, ulid)` index for `/me/jobs`; `FeedQueryPlanTest` checks it reads without a filesort.
  - The Concurrency and QueryPlan suites truncate after each test as well as before, so their rows never leak into a later RefreshDatabase test in the same process.
  - The anchor lookup selects its distance once (`anchor_distance_m`); the newer of two anchors at the same distance wins.
  - The cursor key is derived once per process.

### Build-time decisions

- **Who may act on a task.** `TaskPolicy::view` allows the poster and the accepted worker always, and anyone else only while the task is open and clean; otherwise `404` (`Response::denyAsNotFound`), so a hidden task's existence is not revealed. `cancel` and `addPhoto` first apply `view`, then allow only the poster (`403` for anyone else who can see the task). `viewExactLocation` allows the poster, and the accepted worker while `task_locations.hidden_at` is null or in the future. Posting has no policy method: the active and tier checks run in `TaskService::create` under the poster lock, after the create-key replay, and answer `403 ACCOUNT_SUSPENDED` / `403 TIER_TOO_LOW` rather than a generic `403 FORBIDDEN`.
- **Category label.** Task and card responses label the category with `label_en`, whatever the viewer's language; the app can localise by `key`. (Profile skills use the user's language.)
- **Points and deadline errors.** Below `limits.task_min` and outside the deadline window are `422 VALIDATION_FAILED` on `points` / `deadline_at`, raised by `TaskService::create` after the tier check, so a tier 0 user always sees `TIER_TOO_LOW` first. `deadline_at` must be ISO 8601 with a zone (`2026-10-28T09:00:00Z` or `+08:00`).
- **Idempotency-Key** is checked in `StoreTaskRequest::after()` (errors under `idempotency_key`), not in `rules()`, so the API docs don't list it as a body field.
- **Cancel locks** the poster's `users` row, then the task row (`FOR UPDATE`), re-checks status, and writes `status = cancelled`, `cancel_reason = poster_cancelled`, `cancelled_at`, `applications_open = false`, `version + 1` with `UPDATE … WHERE status = 'open' AND version = ?` before `WalletService::refundPoster`. Two parallel cancels give one refund group and one version bump (`TaskConcurrencyTest`).
- **Photos.** `{url, sort}` only; `sort` is the lowest free number. The status and count are checked before the file is written and again under the task row lock; any failure after the write deletes the file.
- **`distance_km`** on the task detail is computed in PHP (`Geo::distance`, haversine with `Geo::EARTH_RADIUS_M`) from the optional `lat`/`lng` query; the feed computes it in SQL with the same radius. Both round half away from zero to 0.1 km (`Geo::km`).

### Feed (`TaskFeedQuery`)

- With a location: `MBRContains(ST_GeomFromText(<box polygon>, 4326, 'axis-order=long-lat'), tasks.approx_location)` to use the SPATIAL index, then `ST_Distance_Sphere(approx_location, <origin>, 6371008.8) AS distance_m` with `HAVING distance_m <= radius` to trim the box corners. The radius argument is `Geo::EARTH_RADIUS_M`, so SQL distances and `Geo::distance` (task detail) agree. The feed never reads `task_locations`.
- **No index hint (build).** `FeedQueryPlanTest` (about 600 tasks over 40 km, most not open, `ANALYZE TABLE`) shows MySQL 8.4 picks `tasks_approx_location_spatialindex` on its own for 1 km and 3 km queries, also with a category filter, so no `FORCE INDEX` was added. If a later MySQL or real data changes the plan, the fallback is `FORCE INDEX` on radius queries only, and the test stays as it is.
- **One cursor scheme (fix round 1; code review, security L2).** The feed (both sorts), `/me/tasks` and `/me/jobs` use `App\Queries\PageCursor`: a keyset on public values only, `nearest` on (`distance_m`, `ulid`) ascending and the others on (`created_at`, `ulid`) descending, so no numeric id leaves the server. The cursor is `base64url({"k": [...]})` plus a 16-byte HMAC-SHA256 with the app key over the list name (`feed.nearest`, `feed.newest`, `me.tasks`, `me.jobs`) and, for the viewer's own lists, the viewer. Feed cursors are public positions, so any viewer may use them. A made-up, altered, cut or cross-list cursor, or another user's `/me` cursor, is a `422` on `cursor`. Signing was chosen over encryption: the keys are public anyway, and the signature is what rules out tampering. Rotating `APP_KEY` invalidates open cursors, and clients start again from page one. The distance is carried and bound as a round-trip decimal string, because PHP's string cast and PDO bind floats with 14 digits, which skipped or repeated tasks tied at a page edge.

## Spec doc updates (owner applies to the spec doc)

- `limits`: add `task_deadline_min_minutes: 60`, `task_deadline_max_days: 30`, `max_task_photos: 4`.
- `tasks`: add `create_key VARCHAR(64) NULL`, UNIQUE(`poster_id`, `create_key`).
- spec §8: photos are uploaded through `POST /tasks/{ulid}/photos` after create, not inside `TaskService::create`.
- database.md feed sample: replace `ST_Buffer` / `ST_SRID(POINT(lng, lat))` with a polygon built from the four corners of the bounding box and `ST_GeomFromText(..., 4326, 'axis-order=long-lat')`.
- Error codes: `POINTS_OVER_TIER_LIMIT`, `CONTENT_BLOCKED`, `OUTSIDE_SERVICE_AREA`, `LIMIT_REACHED`, `INVALID_TRANSITION`.
