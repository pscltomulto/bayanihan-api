# 0001 — Phase 1 schema decisions

- **Status:** accepted (owner, 2026-10-23)
- **Context:** Phase 1 builds the MySQL schema, models and seed data from `docs/database.md` (exported 2026-10-23). The owner approved the plan in `design/phase-1-plan.html`. Where the decisions below differ from `docs/database.md`, the code follows this record until the spec doc is updated and re-exported.

## Decisions

1. **Sign-up before profile.** `users.barangay_id` and `users.display_name` are nullable. A tier 0 user can exist right after OTP; tier 1 requires both (enforced in Phase 3).
2. **Fee rate as an integer percent.** The `fees` setting stores `"rate_percent": 5` instead of `"rate": 0.05`, so no float ever enters money code. Fee = `max(intdiv(points * rate_percent, 100), min)`.
3. **Launch city is Dumaguete City, Negros Oriental**, not Bongao, Tawi-Tawi. The seeder loads Dumaguete's 30 barangays, all active, with `municipality = dumaguete`. Barangay centers are placeholders until checked against the PSA list.
4. **New `user_stats` table.** One row per user, created with the user and the wallet, so frequent counter updates never lock the `users` row. Columns: `rating_avg` DECIMAL(2,1) default 0.0, `rating_count`, `rating_sum`, `tasks_done`, `tasks_posted`, `tasks_cancelled`, `dropouts`, `disputes_opened`, `disputes_lost`, `reports_received` (all INT UNSIGNED), `last_completed_at` (nullable), `updated_at`; index (`rating_avg`, `rating_count`). The five counters `rating_avg`, `rating_count`, `tasks_done`, `tasks_posted` and `dropouts` move off `users`.
5. **Platform user.** The platform wallet belongs to a system user with phone `+630000000000`, display name "Bayanihan" and status `closed`, found through `config('bayanihan.platform_user_phone')`.
6. **Owner admin from env.** The seeder creates the owner `admin_users` row from `ADMIN_OWNER_NAME`, `ADMIN_OWNER_EMAIL` and `ADMIN_OWNER_PASSWORD` (`config('bayanihan.owner_admin')`), and skips it with a warning when they are not set.
7. **Collation `utf8mb4_0900_ai_ci`**, as database.md specifies (Phase 0 used `utf8mb4_unicode_ci`).
8. **Moderation words seeded empty.** The real lists are added in the admin console, not kept in git.
9. **DB grants test in CI.** `DbGrantsTest` runs when `DB_GRANTS_TEST=1` and creates a throwaway MySQL user to prove the app user cannot `UPDATE` or `DELETE` `ledger_entries` and `admin_logs`.
10. **Cebuano moderation list (owner, 2026-10-23).** `moderation_words.language` is `en`, `fil` or `ceb` (Cebuano, the language of Dumaguete); `tsg` (Tausug) is dropped. The app UI language (`users.language`) stays `en`, `fil`.
11. **Nullable `admin_logs.subject_id` (owner, 2026-10-23).** Settings have a string primary key, so `setting_change` logs use `subject_type = 'setting'`, `subject_id = NULL`, and put the key in `before`/`after`. Every model that can be a log subject or a report target has a short morph alias (`setting`, `wallet`, `ledger_entry`, `category`, `barangay`, `moderation_word`, ...).
12. **Fake payment provider (owner, 2026-10-23).** `PaymentProvider` gains `fake` for the `FakeGateway` driver. `PaymentProvider::assertUsable()` allows `fake` only when `APP_ENV` is `local`, `testing` or `staging` and throws in any other environment; Phase 9 calls it when binding the gateway.

## Spec doc updates the owner must make

The exported files (`docs/spec.md`, `docs/database.md`) are not edited by hand. On the next edit of the spec doc, please change:

- **Admin console:** Filament → Vue 3 + Inertia (spec.md §5.10 and §8; database.md "Admin" section).
- **Launch city:** Bongao, Tawi-Tawi → Dumaguete City, Negros Oriental (spec.md intro and locations; database.md `barangays.municipality` note `bongao` → `dumaguete`).
- **Nullable columns:** `users.display_name` and `users.barangay_id` → Null = Yes.
- **Fee setting:** `fees` starting value `"rate":0.05` → `"rate_percent":5`.
- **`user_stats`:** add the table above, remove `rating_avg`, `rating_count`, `tasks_done`, `tasks_posted` and `dropouts` from `users`, and point references such as "`users.rating_avg`" and "`users.dropouts` goes up by 1" to `user_stats`.
- **`moderation_words.language`:** values `en`, `fil`, `tsg` → `en`, `fil`, `ceb`.
- **`admin_logs.subject_id`:** Null = Yes; note that `setting_change` logs use `subject_type = 'setting'`, a null `subject_id` and the key in `before`/`after`.
- **`cash_ins.provider` / `payment_webhooks.provider`:** add `fake` (development and staging only, never production).
