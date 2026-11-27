<?php

use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Phase 1 schema acceptance test
|--------------------------------------------------------------------------
|
| Encodes docs/database.md (plus the owner overrides: nullable users.barangay_id
| and display_name, counters moved to user_stats, the user_stats table) as data
| and compares it with information_schema of the test database.
|
| Column notation: 'information_schema COLUMN_TYPE', with a trailing '?' when
| the column is nullable ("Null = Yes" in the doc).
|
*/

const SCHEMA_COLLATION = 'utf8mb4_0900_ai_ci';

/**
 * @return list<string>
 */
function schemaSystemTables(): array
{
    return [
        'personal_access_tokens', 'jobs', 'job_batches', 'failed_jobs',
        'cache', 'cache_locks', 'sessions', 'password_reset_tokens',
    ];
}

/**
 * @return array<string, array{columns: array<string, string>, pk: list<string>, unique: list<list<string>>, index: list<list<string>>, spatial: list<list<string>>}>
 */
function expectedSchema(): array
{
    $big = 'bigint unsigned';
    $bigN = 'bigint unsigned?';
    $uint = 'int unsigned';
    $bool = 'tinyint(1)';
    $ulid = 'char(26)';
    $ts = 'timestamp';
    $tsN = 'timestamp?';
    $createdUpdated = ['created_at' => $ts, 'updated_at' => $ts];
    $createdUpdatedDeletedN = ['created_at' => $tsN, 'updated_at' => $tsN, 'deleted_at' => $tsN];

    $table = fn (array $columns, array $pk = ['id'], array $unique = [], array $index = [], array $spatial = []) => compact('columns', 'pk', 'unique', 'index', 'spatial');

    return [
        'users' => $table([
            'id' => $big, 'ulid' => $ulid, 'phone' => 'varchar(16)', 'phone_verified_at' => $tsN,
            'display_name' => 'varchar(40)?', 'photo_path' => 'varchar(255)?', 'barangay_id' => $bigN,
            'bio' => 'varchar(300)?', 'language' => 'varchar(5)', 'tier' => 'tinyint unsigned',
            'legal_name' => 'varchar(120)?', 'birth_date' => 'date?', 'status' => 'varchar(32)',
            'suspended_reason' => 'varchar(255)?', 'last_active_at' => $tsN, 'reverify_required_at' => $tsN,
            'dormant_review_required_at' => $tsN, 'session_version' => 'int unsigned',
            ...$createdUpdatedDeletedN,
        ], unique: [['ulid'], ['phone']], index: [['barangay_id'], ['status']]),

        'user_stats' => $table([
            'user_id' => $big, 'rating_avg' => 'decimal(2,1)', 'rating_count' => $uint, 'rating_sum' => $uint,
            'tasks_done' => $uint, 'tasks_posted' => $uint, 'tasks_cancelled' => $uint, 'dropouts' => $uint,
            'disputes_opened' => $uint, 'disputes_lost' => $uint, 'reports_received' => $uint,
            'last_completed_at' => $tsN, 'standing' => 'tinyint unsigned', 'updated_at' => $ts,
        ], pk: ['user_id'], index: [['rating_avg', 'rating_count'], ['standing']]),

        'user_skills' => $table([
            'user_id' => $big, 'category_id' => $big,
        ], pk: ['user_id', 'category_id']),

        'user_category_stats' => $table([
            'user_id' => $big, 'category_id' => $big, 'completed_count' => $uint,
            'rating_sum' => $uint, 'rating_count' => $uint,
        ], pk: ['user_id', 'category_id']),

        'devices' => $table([
            'id' => $big, 'user_id' => $big, 'personal_access_token_id' => $bigN, 'fcm_token' => 'varchar(255)', 'platform' => 'varchar(16)',
            'app_version' => 'varchar(16)?', 'last_seen_at' => $ts,
        ], unique: [['fcm_token']]),

        'otp_codes' => $table([
            'id' => $big, 'phone' => 'varchar(16)', 'code_hash' => 'varchar(255)', 'attempts' => 'tinyint unsigned',
            'expires_at' => $ts, 'consumed_at' => $tsN, 'ip' => 'varchar(45)', 'created_at' => $ts,
        ], index: [['phone']]),

        'payout_accounts' => $table([
            'id' => $big, 'ulid' => $ulid, 'user_id' => $big, 'channel' => 'varchar(16)', 'account_number' => 'varchar(16)',
            'account_name' => 'varchar(120)', 'is_default' => $bool, 'default_key' => $bigN,
            ...$createdUpdatedDeletedN,
        ], unique: [['ulid'], ['default_key']]),

        'verifications' => $table([
            'id' => $big, 'user_id' => $big, 'id_type' => 'varchar(32)', 'id_image_path' => 'varchar(255)?',
            'selfie_path' => 'varchar(255)?', 'status' => 'varchar(32)', 'reject_reason' => 'varchar(32)?',
            'reviewed_by' => $bigN, 'reviewed_at' => $tsN, 'images_purged_at' => $tsN, 'revoked_at' => $tsN,
            ...$createdUpdated,
        ], index: [['status', 'created_at'], ['user_id']]),

        'wallets' => $table([
            'user_id' => $big, 'available' => $uint, 'locked' => $uint, 'pending_cash_out' => $uint,
            'lifetime_earned' => $uint, 'lifetime_cash_in' => $uint, 'cash_out_frozen' => $bool,
            'version' => $uint, 'updated_at' => $ts,
        ], pk: ['user_id']),

        'ledger_entries' => $table([
            'id' => $big, 'group_ulid' => $ulid, 'wallet_user_id' => $big, 'type' => 'varchar(32)',
            'bucket' => 'varchar(16)', 'amount' => 'int', 'balance_after' => $uint, 'task_id' => $bigN,
            'cash_in_id' => $bigN, 'cash_out_id' => $bigN, 'dispute_id' => $bigN, 'admin_user_id' => $bigN,
            'reason' => 'varchar(255)?', 'idempotency_key' => 'varchar(100)', 'created_at' => $ts,
        ], unique: [['idempotency_key']], index: [['group_ulid'], ['wallet_user_id', 'created_at'], ['task_id'], ['created_at', 'type'], ['wallet_user_id', 'group_ulid']]),

        'cash_ins' => $table([
            'id' => $big, 'ulid' => $ulid, 'user_id' => $big, 'points' => $uint, 'amount_charged_centavos' => $uint,
            'provider' => 'varchar(16)', 'channel' => 'varchar(16)', 'provider_ref' => 'varchar(100)?',
            'checkout_url' => 'varchar(500)?', 'status' => 'varchar(32)', 'paid_at' => $tsN,
            'request_key' => 'varchar(64)?', 'expires_at' => $tsN, 'failure_reason' => 'varchar(32)?',
            ...$createdUpdated,
        ], unique: [['ulid'], ['provider_ref'], ['user_id', 'request_key']], index: [['user_id', 'created_at'], ['status', 'expires_at'], ['user_id', 'status', 'paid_at'], ['paid_at']]),

        'cash_outs' => $table([
            'id' => $big, 'ulid' => $ulid, 'user_id' => $big, 'payout_account_id' => $big,
            'channel' => 'varchar(16)', 'account_number' => 'varchar(16)', 'account_name' => 'varchar(120)',
            'points' => $uint, 'fee' => $uint, 'net_amount' => $uint, 'provider' => 'varchar(16)', 'provider_ref' => 'varchar(100)?',
            'status' => 'varchar(32)', 'failure_reason' => 'varchar(255)?', 'retry_count' => 'tinyint unsigned',
            'paid_at' => $tsN, 'request_key' => 'varchar(64)?', 'attempt' => 'tinyint unsigned', 'attempted_at' => $tsN,
            'outcome_unknown' => $bool, 'gave_up_at' => $tsN, 'failed_at' => $tsN, 'held_reason' => 'varchar(32)?', 'reversed_at' => $tsN,
            ...$createdUpdated,
        ], unique: [['ulid'], ['provider_ref'], ['user_id', 'request_key']], index: [['status', 'created_at'], ['user_id', 'created_at'], ['paid_at'], ['status', 'failed_at']]),

        'payment_webhooks' => $table([
            'id' => $big, 'provider' => 'varchar(16)', 'event_id' => 'varchar(100)', 'event_type' => 'varchar(64)',
            'signature_valid' => $bool, 'payload' => 'json', 'processed_at' => $tsN, 'error' => 'text?',
            'attempts' => 'tinyint unsigned', 'event_ref' => 'varchar(100)?', 'created_at' => $ts,
        ], unique: [['provider', 'event_id']], index: [['processed_at', 'created_at'], ['provider', 'event_ref']]),

        'categories' => $table([
            'id' => $big, 'key' => 'varchar(32)', 'label_en' => 'varchar(40)', 'label_fil' => 'varchar(40)',
            'icon' => 'varchar(40)', 'sort' => 'smallint unsigned', 'active' => $bool,
        ], unique: [['key']]),

        'barangays' => $table([
            'id' => $big, 'municipality' => 'varchar(40)', 'key' => 'varchar(40)', 'name' => 'varchar(60)',
            'center' => 'point', 'radius_m' => $uint, 'active' => $bool,
        ], unique: [['municipality', 'key']], spatial: [['center']]),

        'settings' => $table([
            'key' => 'varchar(64)', 'value' => 'json', 'updated_by' => $bigN, 'updated_at' => $ts,
        ], pk: ['key']),

        'moderation_words' => $table([
            'id' => $big, 'word' => 'varchar(80)', 'language' => 'varchar(8)', 'action' => 'varchar(16)',
            ...$createdUpdated,
        ], unique: [['word', 'language']]),

        'tasks' => $table([
            'id' => $big, 'ulid' => $ulid, 'poster_id' => $big, 'worker_id' => $bigN, 'category_id' => $big,
            'barangay_id' => $big, 'title' => 'varchar(60)', 'description' => 'text', 'points' => $uint,
            'fee' => $uint, 'approx_location' => 'point', 'approx_anchor' => $bool, 'location_source' => 'varchar(16)',
            'checkin_flag' => $bool, 'deadline_at' => $ts, 'status' => 'varchar(32)',
            'cancel_reason' => 'varchar(32)?', 'applicant_count' => 'smallint unsigned',
            'shortlist_count' => 'tinyint unsigned', 'applications_open' => $bool,
            'applications_closed_reason' => 'varchar(32)?', 'applications_closed_by_poster' => $bool, 'first_applicant_at' => $tsN,
            'reopen_count' => 'tinyint unsigned', 'reopened_at' => $tsN, 'accepted_at' => $tsN, 'started_at' => $tsN,
            'proof_submitted_at' => $tsN, 'completed_at' => $tsN, 'cancelled_at' => $tsN,
            'auto_release_at' => $tsN, 'completed_by' => 'varchar(16)?', 'proof_note' => 'varchar(300)?',
            'moderation' => 'varchar(16)', 'report_count' => 'smallint unsigned', 'poster_rated' => $bool,
            'worker_rated' => $bool, 'version' => $uint, 'create_key' => 'varchar(64)?', 'standing_band' => 'tinyint unsigned',
            'proof_photos_required' => $bool, 'pick_reminded_at' => $tsN, 'deadline_reminded_at' => $tsN, 'auto_release_warned_at' => $tsN,
            'cancel_requested_by' => $bigN, 'cancel_requested_at' => $tsN,
            'poster_cancel_cooldown_until' => $tsN, 'worker_cancel_cooldown_until' => $tsN,
            ...$createdUpdatedDeletedN,
        ], unique: [['ulid'], ['poster_id', 'create_key']], index: [
            ['status', 'moderation', 'standing_band', 'created_at', 'ulid'],
            ['status', 'moderation', 'category_id', 'standing_band', 'created_at', 'ulid'],
            ['status', 'moderation', 'barangay_id', 'standing_band', 'created_at', 'ulid'],
            ['poster_id', 'created_at', 'ulid'],
            ['worker_id', 'status'],
            ['worker_id', 'created_at', 'ulid'],
            ['status', 'auto_release_at'],
            ['status', 'deadline_at'],
            ['created_at'],
            ['completed_at'],
        ], spatial: [['approx_location']]),

        'task_locations' => $table([
            'task_id' => $big, 'location' => 'point', 'landmark' => 'varchar(120)?', 'address_text' => 'varchar(200)?',
            'start_location' => 'point?', 'start_distance_m' => 'int unsigned?', 'proof_location' => 'point?',
            'proof_distance_m' => 'int unsigned?', 'hidden_at' => $tsN,
            ...$createdUpdated,
        ], pk: ['task_id']),

        'task_photos' => $table([
            'id' => $big, 'task_id' => $big, 'kind' => 'varchar(16)', 'path' => 'varchar(255)',
            'sort' => 'tinyint unsigned', 'created_at' => $ts,
        ], index: [['task_id', 'kind', 'sort']]),

        'task_released_workers' => $table([
            'task_id' => $big, 'worker_id' => $big, 'reason' => 'varchar(255)?', 'released_at' => $ts,
        ], pk: ['task_id', 'worker_id']),

        'applications' => $table([
            'id' => $big, 'ulid' => $ulid, 'task_id' => $big, 'worker_id' => $big, 'note' => 'varchar(300)?',
            'earliest_start_at' => $ts, 'distance_m' => 'int unsigned?', 'category_done' => $uint,
            'match_score' => 'tinyint unsigned', 'shortlisted' => $bool, 'poster_questions' => 'tinyint unsigned',
            'worker_questions' => 'tinyint unsigned', 'status' => 'varchar(32)', 'decided_at' => $tsN,
            ...$createdUpdated,
        ], unique: [['ulid'], ['task_id', 'worker_id']], index: [
            ['task_id', 'status', 'match_score'],
            ['task_id', 'status', 'distance_m'],
            ['task_id', 'status', 'earliest_start_at'],
            ['worker_id', 'created_at', 'ulid'],
        ]),

        'application_photos' => $table([
            'id' => $big, 'application_id' => $big, 'path' => 'varchar(255)', 'sort' => 'tinyint unsigned',
            'created_at' => $ts,
        ]),

        'application_messages' => $table([
            'id' => $big, 'application_id' => $big, 'sender_id' => $big, 'body' => 'varchar(300)',
            'created_at' => $ts,
        ], index: [['application_id', 'created_at']]),

        'chat_messages' => $table([
            'id' => $big, 'ulid' => $ulid, 'task_id' => $big, 'worker_id' => $big, 'sender_id' => $bigN, 'type' => 'varchar(16)', 'body' => 'varchar(1000)?',
            'image_path' => 'varchar(255)?', 'flagged' => $bool, 'created_at' => $ts,
        ], unique: [['ulid']], index: [['task_id', 'worker_id', 'id']]),

        'chat_reads' => $table([
            'task_id' => $big, 'user_id' => $big, 'last_read_message_id' => $bigN, 'updated_at' => $ts,
        ], pk: ['task_id', 'user_id']),

        'notifications' => $table([
            'id' => 'char(36)', 'type' => 'varchar(255)', 'notifiable_type' => 'varchar(255)',
            'notifiable_id' => $big, 'data' => 'json', 'read_at' => $tsN,
            ...$createdUpdated,
        ], index: [['notifiable_type', 'notifiable_id', 'created_at', 'id'], ['notifiable_type', 'notifiable_id', 'read_at']]),

        'ratings' => $table([
            'id' => $big, 'task_id' => $big, 'from_user_id' => $big, 'to_user_id' => $big,
            'role_of_rated' => 'varchar(16)', 'stars' => 'tinyint unsigned', 'comment' => 'varchar(300)?',
            'visible' => $bool, 'created_at' => $ts, 'ulid' => $ulid,
        ], unique: [['task_id', 'from_user_id'], ['ulid']], index: [['to_user_id', 'visible', 'created_at'], ['visible', 'task_id']]),

        'disputes' => $table([
            'id' => $big, 'ulid' => $ulid, 'task_id' => $big, 'opened_by' => $big, 'reason' => 'varchar(32)',
            'statement_poster' => 'text?', 'statement_worker' => 'text?', 'status' => 'varchar(32)',
            'response_due_at' => $ts, 'decision_due_at' => $ts, 'outcome' => 'varchar(32)?',
            'worker_share' => 'int unsigned?', 'admin_user_id' => $bigN, 'admin_note' => 'text?',
            'resolved_at' => $tsN, 'sla_alerted_at' => $tsN, ...$createdUpdated,
        ], unique: [['ulid']], index: [['status', 'decision_due_at'], ['task_id']]),

        'dispute_evidence' => $table([
            'id' => $big, 'dispute_id' => $big, 'user_id' => $big, 'path' => 'varchar(255)', 'created_at' => $ts, 'ulid' => $ulid,
        ], unique: [['ulid']], index: [['dispute_id', 'user_id']]),

        'reports' => $table([
            'id' => $big, 'reporter_id' => $big, 'reportable_type' => 'varchar(255)', 'reportable_id' => $big,
            'reported_user_id' => $big, 'reason' => 'varchar(32)', 'details' => 'varchar(500)?',
            'status' => 'varchar(32)', 'action_taken' => 'varchar(32)?', 'reviewed_by' => $bigN,
            'reviewed_at' => $tsN, ...$createdUpdated,
        ], unique: [['reporter_id', 'reportable_type', 'reportable_id']], index: [['status', 'created_at'], ['reportable_type', 'reportable_id', 'status']]),

        'admin_users' => $table([
            'id' => $big, 'name' => 'varchar(80)', 'email' => 'varchar(191)', 'password' => 'varchar(255)',
            'role' => 'varchar(16)', 'two_factor_secret' => 'text?', 'two_factor_recovery_codes' => 'text?',
            'linked_user_id' => $bigN, 'active' => $bool, 'last_login_at' => $tsN,
            'two_factor_confirmed_at' => $tsN, 'password_changed_at' => $tsN, 'session_version' => 'int unsigned',
            ...$createdUpdated,
        ], unique: [['email'], ['linked_user_id']]),

        'admin_logs' => $table([
            'id' => $big, 'admin_user_id' => $big, 'role' => 'varchar(16)', 'action' => 'varchar(32)',
            'subject_type' => 'varchar(255)', 'subject_id' => $bigN, 'before' => 'json?', 'after' => 'json?',
            'amount' => 'int?', 'reason' => 'varchar(500)', 'approved_by' => $bigN, 'ip' => 'varchar(45)',
            'created_at' => $ts,
        ], index: [['subject_type', 'subject_id', 'created_at']]),

        // Phase 8b (decision 0008, Q17): pending second approvals of adjustments.
        'adjustment_requests' => $table([
            'id' => $big, 'ulid' => $ulid, 'user_id' => $big, 'amount' => 'int', 'reason' => 'varchar(255)',
            'requested_by' => $big, 'status' => 'varchar(32)', 'decided_by' => $bigN, 'decided_at' => $tsN,
            'idempotency_key' => 'varchar(89)', 'expires_at' => $ts, ...$createdUpdated,
        ], unique: [['ulid'], ['idempotency_key']], index: [['status', 'created_at']]),

        // Phase 8b (decision 0008, Q19): flags raised by the daily fraud job.
        'fraud_flags' => $table([
            'id' => $big, 'ulid' => $ulid, 'kind' => 'varchar(32)', 'user_id' => $big, 'other_user_id' => $bigN,
            'details' => 'json', 'status' => 'varchar(32)', 'reviewed_by' => $bigN, 'reviewed_at' => $tsN,
            'dedupe_key' => 'varchar(100)', 'open_key' => 'varchar(100)?', ...$createdUpdated,
        ], unique: [['ulid'], ['open_key']], index: [['status', 'created_at'], ['dedupe_key']]),
    ];
}

/**
 * Foreign keys: [table, column, referenced table, referenced column].
 *
 * @return list<array{string, string, string, string}>
 */
function expectedForeignKeys(): array
{
    return [
        ['users', 'barangay_id', 'barangays', 'id'],
        ['user_stats', 'user_id', 'users', 'id'],
        ['user_skills', 'user_id', 'users', 'id'],
        ['user_skills', 'category_id', 'categories', 'id'],
        ['user_category_stats', 'user_id', 'users', 'id'],
        ['user_category_stats', 'category_id', 'categories', 'id'],
        ['devices', 'user_id', 'users', 'id'],
        ['devices', 'personal_access_token_id', 'personal_access_tokens', 'id'],
        ['payout_accounts', 'user_id', 'users', 'id'],
        ['verifications', 'user_id', 'users', 'id'],
        ['verifications', 'reviewed_by', 'admin_users', 'id'],
        ['wallets', 'user_id', 'users', 'id'],
        ['ledger_entries', 'wallet_user_id', 'wallets', 'user_id'],
        ['ledger_entries', 'task_id', 'tasks', 'id'],
        ['ledger_entries', 'cash_in_id', 'cash_ins', 'id'],
        ['ledger_entries', 'cash_out_id', 'cash_outs', 'id'],
        ['ledger_entries', 'dispute_id', 'disputes', 'id'],
        ['ledger_entries', 'admin_user_id', 'admin_users', 'id'],
        ['cash_ins', 'user_id', 'users', 'id'],
        ['cash_outs', 'user_id', 'users', 'id'],
        ['cash_outs', 'payout_account_id', 'payout_accounts', 'id'],
        ['settings', 'updated_by', 'admin_users', 'id'],
        ['tasks', 'poster_id', 'users', 'id'],
        ['tasks', 'worker_id', 'users', 'id'],
        ['tasks', 'category_id', 'categories', 'id'],
        ['tasks', 'barangay_id', 'barangays', 'id'],
        ['tasks', 'cancel_requested_by', 'users', 'id'],
        ['task_locations', 'task_id', 'tasks', 'id'],
        ['task_photos', 'task_id', 'tasks', 'id'],
        ['task_released_workers', 'task_id', 'tasks', 'id'],
        ['task_released_workers', 'worker_id', 'users', 'id'],
        ['applications', 'task_id', 'tasks', 'id'],
        ['applications', 'worker_id', 'users', 'id'],
        ['application_photos', 'application_id', 'applications', 'id'],
        ['application_messages', 'application_id', 'applications', 'id'],
        ['application_messages', 'sender_id', 'users', 'id'],
        ['chat_messages', 'task_id', 'tasks', 'id'],
        ['chat_messages', 'sender_id', 'users', 'id'],
        ['chat_messages', 'worker_id', 'users', 'id'],
        ['chat_reads', 'task_id', 'tasks', 'id'],
        ['chat_reads', 'user_id', 'users', 'id'],
        ['ratings', 'task_id', 'tasks', 'id'],
        ['ratings', 'from_user_id', 'users', 'id'],
        ['ratings', 'to_user_id', 'users', 'id'],
        ['disputes', 'task_id', 'tasks', 'id'],
        ['disputes', 'opened_by', 'users', 'id'],
        ['disputes', 'admin_user_id', 'admin_users', 'id'],
        ['dispute_evidence', 'dispute_id', 'disputes', 'id'],
        ['dispute_evidence', 'user_id', 'users', 'id'],
        ['reports', 'reporter_id', 'users', 'id'],
        ['reports', 'reported_user_id', 'users', 'id'],
        ['reports', 'reviewed_by', 'admin_users', 'id'],
        ['admin_users', 'linked_user_id', 'users', 'id'],
        ['admin_logs', 'admin_user_id', 'admin_users', 'id'],
        ['admin_logs', 'approved_by', 'admin_users', 'id'],
        ['adjustment_requests', 'user_id', 'users', 'id'],
        ['adjustment_requests', 'requested_by', 'admin_users', 'id'],
        ['adjustment_requests', 'decided_by', 'admin_users', 'id'],
        ['fraud_flags', 'user_id', 'users', 'id'],
        ['fraud_flags', 'other_user_id', 'users', 'id'],
        ['fraud_flags', 'reviewed_by', 'admin_users', 'id'],
    ];
}

function schemaName(): string
{
    return DB::connection()->getDatabaseName();
}

/**
 * @return array<string, array{type: string, nullable: bool, collation: ?string, srs: ?int, data_type: string}>
 */
function schemaColumns(string $table): array
{
    $rows = DB::select(
        'SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, DATA_TYPE AS data_type, IS_NULLABLE AS is_nullable,
                COLLATION_NAME AS collation_name, SRS_ID AS srs_id
         FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
        [schemaName(), $table],
    );

    $columns = [];
    foreach ($rows as $row) {
        $columns[$row->column_name] = [
            'type' => strtolower($row->column_type),
            'data_type' => strtolower($row->data_type),
            'nullable' => $row->is_nullable === 'YES',
            'collation' => $row->collation_name,
            'srs' => $row->srs_id === null ? null : (int) $row->srs_id,
        ];
    }

    return $columns;
}

/**
 * @return array<string, array{unique: bool, type: string, columns: list<string>}>
 */
function schemaIndexes(string $table): array
{
    $rows = DB::select(
        'SELECT INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, INDEX_TYPE AS index_type, COLUMN_NAME AS column_name
         FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        [schemaName(), $table],
    );

    $indexes = [];
    foreach ($rows as $row) {
        $indexes[$row->index_name] ??= [
            'unique' => (int) $row->non_unique === 0,
            'type' => strtoupper($row->index_type),
            'columns' => [],
        ];
        $indexes[$row->index_name]['columns'][] = $row->column_name;
    }

    return $indexes;
}

/**
 * @param  list<string>  $columns
 */
function schemaHasIndex(string $table, array $columns, ?bool $unique = null, ?string $type = null): bool
{
    foreach (schemaIndexes($table) as $name => $index) {
        if ($name === 'PRIMARY' || $index['columns'] !== $columns) {
            continue;
        }
        if ($unique !== null && $index['unique'] !== $unique) {
            continue;
        }
        if ($type !== null && $index['type'] !== $type) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * @return array<string, array{string}>
 */
function schemaDatasetOf(callable $filter): array
{
    $rows = [];
    foreach (expectedSchema() as $table => $spec) {
        if ($filter($spec)) {
            $rows[$table] = [$table];
        }
    }

    return $rows;
}

dataset('app tables', fn () => schemaDatasetOf(fn () => true));
dataset('system tables', fn () => array_combine(schemaSystemTables(), array_map(fn ($t) => [$t], schemaSystemTables())));
dataset('all tables', fn () => schemaDatasetOf(fn () => true) + array_combine(schemaSystemTables(), array_map(fn ($t) => [$t], schemaSystemTables())));
dataset('tables with unique keys', function () {
    $rows = [];
    foreach (expectedSchema() as $table => $spec) {
        foreach ($spec['unique'] as $columns) {
            $rows["$table UNIQUE (".implode(', ', $columns).')'] = [$table, $columns];
        }
    }

    return $rows;
});
dataset('tables with indexes', function () {
    $rows = [];
    foreach (expectedSchema() as $table => $spec) {
        foreach ($spec['index'] as $columns) {
            $rows["$table INDEX (".implode(', ', $columns).')'] = [$table, $columns];
        }
    }

    return $rows;
});
dataset('tables with spatial indexes', function () {
    $rows = [];
    foreach (expectedSchema() as $table => $spec) {
        foreach ($spec['spatial'] as $columns) {
            $rows["$table SPATIAL (".implode(', ', $columns).')'] = [$table, $columns];
        }
    }

    return $rows;
});
dataset('foreign keys', function () {
    $rows = [];
    foreach (expectedForeignKeys() as [$table, $column, $refTable, $refColumn]) {
        $rows["$table.$column -> $refTable.$refColumn"] = [$table, $column, $refTable, $refColumn];
    }

    return $rows;
});

// ---------------------------------------------------------------------------
// Tables
// ---------------------------------------------------------------------------

it('defines 35 app tables: the 32 from database.md plus user_stats, adjustment_requests and fraud_flags', function () {
    expect(array_keys(expectedSchema()))->toHaveCount(35)->toContain('user_stats', 'notifications', 'adjustment_requests', 'fraud_flags');
});

it('creates app table :table', function (string $table) {
    $exists = DB::selectOne(
        'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
        [schemaName(), $table],
    )->n;

    expect((int) $exists)->toBe(1);
})->with('app tables');

it('creates Laravel system table :table', function (string $table) {
    $exists = DB::selectOne(
        'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
        [schemaName(), $table],
    )->n;

    expect((int) $exists)->toBe(1);
})->with('system tables');

it('uses the InnoDB engine for table :table', function (string $table) {
    $engine = DB::selectOne(
        'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
        [schemaName(), $table],
    )?->engine;

    expect($engine)->toBe('InnoDB');
})->with('all tables');

it('uses utf8mb4_0900_ai_ci as the collation of table :table', function (string $table) {
    $collation = DB::selectOne(
        'SELECT TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
        [schemaName(), $table],
    )?->collation;

    expect($collation)->toBe(SCHEMA_COLLATION);
})->with('all tables');

/**
 * Text columns that deliberately use another collation (decision 0002 addendum).
 */
const COLUMN_COLLATIONS = ['ledger_entries.idempotency_key' => 'ascii_bin', 'cash_ins.request_key' => 'ascii_bin', 'cash_outs.request_key' => 'ascii_bin'];

it('uses utf8mb4_0900_ai_ci for every text column of table :table', function (string $table) {
    $columns = array_filter(schemaColumns($table), fn (array $column, string $name) => ! isset(COLUMN_COLLATIONS["{$table}.{$name}"]), ARRAY_FILTER_USE_BOTH);
    $collations = array_unique(array_filter(array_column($columns, 'collation')));

    // Tables without text columns (e.g. wallets) have no column collation to check.
    expect(array_values(array_diff($collations, [SCHEMA_COLLATION])))->toBe([]);
})->with('app tables');

it('uses :dataset', function (string $column, string $collation) {
    [$table, $name] = explode('.', $column);

    expect(schemaColumns($table)[$name]['collation'])->toBe($collation);
})->with(array_map(null, array_keys(COLUMN_COLLATIONS), COLUMN_COLLATIONS));

// ---------------------------------------------------------------------------
// Columns
// ---------------------------------------------------------------------------

it('has exactly the documented columns on table :table', function (string $table) {
    $expected = array_keys(expectedSchema()[$table]['columns']);
    $actual = array_keys(schemaColumns($table));
    sort($expected);
    sort($actual);

    expect($actual)->toBe($expected);
})->with('app tables');

it('has the documented column types on table :table', function (string $table) {
    $actual = schemaColumns($table);
    $types = [];
    foreach (expectedSchema()[$table]['columns'] as $column => $spec) {
        $types[$column] = rtrim($spec, '?');
    }

    $found = array_intersect_key(array_map(fn ($c) => $c['type'], $actual), $types);
    ksort($found);
    ksort($types);

    expect($found)->toBe($types);
})->with('app tables');

it('has the documented nullability on table :table', function (string $table) {
    $actual = schemaColumns($table);
    $expected = [];
    foreach (expectedSchema()[$table]['columns'] as $column => $spec) {
        $expected[$column] = str_ends_with($spec, '?');
    }

    $found = array_intersect_key(array_map(fn ($c) => $c['nullable'], $actual), $expected);
    ksort($found);
    ksort($expected);

    expect($found)->toBe($expected);
})->with('app tables');

it('limits deleted_at to users, tasks and payout_accounts', function () {
    $withDeletedAt = [];
    foreach (array_keys(expectedSchema()) as $table) {
        if (array_key_exists('deleted_at', schemaColumns($table))) {
            $withDeletedAt[] = $table;
        }
    }
    sort($withDeletedAt);

    expect($withDeletedAt)->toBe(['payout_accounts', 'tasks', 'users']);
});

it('has no updated_at on the insert-only and created_at-only tables', function () {
    $createdAtOnly = [
        'ledger_entries', 'admin_logs', 'otp_codes', 'task_photos', 'application_photos',
        'application_messages', 'chat_messages', 'payment_webhooks', 'dispute_evidence', 'ratings',
    ];

    foreach ($createdAtOnly as $table) {
        $columns = schemaColumns($table);
        $this->assertArrayHasKey('created_at', $columns, "$table.created_at");
        $this->assertArrayNotHasKey('updated_at', $columns, "$table.updated_at");
    }
});

it('stores points, balances and ledger amounts as integers, never decimals or floats', function () {
    $decimals = [];
    foreach (array_keys(expectedSchema()) as $table) {
        foreach (schemaColumns($table) as $column => $info) {
            if (in_array($info['data_type'], ['decimal', 'numeric', 'float', 'double'], true)) {
                $decimals[] = "$table.$column";
            }
        }
    }

    expect($decimals)->toBe(['user_stats.rating_avg']);
});

it('stores ledger amount as signed int and wallet balances as unsigned int', function () {
    $ledger = schemaColumns('ledger_entries');
    $wallet = schemaColumns('wallets');

    expect($ledger['amount']['type'] ?? null)->toBe('int')
        ->and($ledger['balance_after']['type'] ?? null)->toBe('int unsigned')
        ->and($wallet['available']['type'] ?? null)->toBe('int unsigned')
        ->and($wallet['locked']['type'] ?? null)->toBe('int unsigned')
        ->and($wallet['pending_cash_out']['type'] ?? null)->toBe('int unsigned');
});

it('declares every POINT column as SRID 4326', function () {
    $points = [
        'barangays' => ['center'],
        'tasks' => ['approx_location'],
        'task_locations' => ['location', 'start_location', 'proof_location'],
    ];

    foreach ($points as $table => $columns) {
        $actual = schemaColumns($table);
        foreach ($columns as $column) {
            $this->assertSame('point', $actual[$column]['data_type'] ?? null, "$table.$column data type");
            $this->assertSame(4326, $actual[$column]['srs'] ?? null, "$table.$column SRID");
        }
    }
});

it('has the documented defaults on users and user_stats', function () {
    $default = fn (string $table, string $column) => DB::selectOne(
        'SELECT COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [schemaName(), $table, $column],
    )?->d;

    expect($default('users', 'language'))->toBe('fil')
        ->and((string) $default('users', 'tier'))->toBe('0')
        ->and((string) $default('user_stats', 'rating_avg'))->toBe('0.0');
});

it('has no default on applications.match_score, so the server must compute it', function () {
    $column = DB::selectOne(
        'SELECT COLUMN_DEFAULT AS d, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [schemaName(), 'applications', 'match_score'],
    );

    expect($column->d)->toBeNull()
        ->and($column->n)->toBe('NO');
});

// ---------------------------------------------------------------------------
// Keys and indexes (matched by columns, not by index name)
// ---------------------------------------------------------------------------

it('has the documented primary key on table :table', function (string $table) {
    $primary = schemaIndexes($table)['PRIMARY']['columns'] ?? null;

    expect($primary)->toBe(expectedSchema()[$table]['pk']);
})->with('app tables');

it('has the documented unique key :table :columns', function (string $table, array $columns) {
    $this->assertTrue(schemaHasIndex($table, $columns, unique: true), "Missing UNIQUE ($table: ".implode(', ', $columns).')');
})->with('tables with unique keys');

it('has the documented index :table :columns', function (string $table, array $columns) {
    $this->assertTrue(schemaHasIndex($table, $columns), "Missing INDEX ($table: ".implode(', ', $columns).')');
})->with('tables with indexes');

it('has the documented spatial index :table :columns', function (string $table, array $columns) {
    $this->assertTrue(schemaHasIndex($table, $columns, type: 'SPATIAL'), "Missing SPATIAL ($table: ".implode(', ', $columns).')');
})->with('tables with spatial indexes');

it('has exactly the 9 documented composite indexes on tasks', function () {
    $composite = array_filter(
        schemaIndexes('tasks'),
        fn ($index, $name) => $name !== 'PRIMARY' && $index['type'] !== 'SPATIAL' && count($index['columns']) > 1,
        ARRAY_FILTER_USE_BOTH,
    );

    // 7 documented composites, UNIQUE(poster_id, create_key) and (worker_id, created_at, ulid) (decision 0004); MySQL may add FK helper indexes but those are single-column.
    expect($composite)->toHaveCount(9);
});

// ---------------------------------------------------------------------------
// Foreign keys
// ---------------------------------------------------------------------------

it('has the foreign key :table.:column -> :refTable.:refColumn', function (string $table, string $column, string $refTable, string $refColumn) {
    $found = DB::selectOne(
        'SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
           AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
        [schemaName(), $table, $column, $refTable, $refColumn],
    )->n;

    expect((int) $found)->toBe(1);
})->with('foreign keys');

it('declares every foreign key with ON DELETE RESTRICT, except devices.personal_access_token_id', function () {
    $rules = DB::select(
        'SELECT DISTINCT rc.DELETE_RULE AS delete_rule FROM information_schema.REFERENTIAL_CONSTRAINTS rc
         JOIN information_schema.KEY_COLUMN_USAGE k
           ON k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.TABLE_NAME = rc.TABLE_NAME
         WHERE rc.CONSTRAINT_SCHEMA = ? AND rc.TABLE_NAME IN ('.implode(',', array_fill(0, count(expectedSchema()), '?')).')
           AND NOT (k.TABLE_NAME = \'devices\' AND k.COLUMN_NAME = \'personal_access_token_id\')',
        [schemaName(), ...array_keys(expectedSchema())],
    );

    expect(array_column($rules, 'delete_rule'))->toBe(['RESTRICT']);
});

it('deletes a device with the access token it was registered with (decision 0003)', function () {
    $rule = DB::selectOne(
        'SELECT rc.DELETE_RULE AS delete_rule FROM information_schema.REFERENTIAL_CONSTRAINTS rc
         JOIN information_schema.KEY_COLUMN_USAGE k
           ON k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.TABLE_NAME = rc.TABLE_NAME
         WHERE rc.CONSTRAINT_SCHEMA = ? AND k.TABLE_NAME = \'devices\' AND k.COLUMN_NAME = \'personal_access_token_id\'',
        [schemaName()],
    );

    expect($rule?->delete_rule)->toBe('CASCADE');
});

it('does not add foreign keys beyond the documented ones', function () {
    $actual = DB::select(
        'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS rt, REFERENCED_COLUMN_NAME AS rc
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ('.implode(',', array_fill(0, count(expectedSchema()), '?')).')',
        [schemaName(), ...array_keys(expectedSchema())],
    );

    $actual = array_map(fn ($r) => "$r->t.$r->c -> $r->rt.$r->rc", $actual);
    $expected = array_map(fn ($f) => "$f[0].$f[1] -> $f[2].$f[3]", expectedForeignKeys());
    sort($actual);
    sort($expected);

    expect($actual)->toBe($expected);
});
