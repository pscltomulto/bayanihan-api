<?php

use App\Support\FrontendOrigins;

return [

    /*
    |--------------------------------------------------------------------------
    | Platform user
    |--------------------------------------------------------------------------
    |
    | The system user that owns the platform wallet (fees). It is created by
    | the seeder with status "closed" and found by this phone number.
    |
    */

    'platform_user_phone' => '+630000000000',

    /*
    |--------------------------------------------------------------------------
    | Owner admin
    |--------------------------------------------------------------------------
    |
    | The first admin_users row (role "owner"), created by the seeder only
    | when all three values are set.
    |
    */

    'owner_admin' => [
        'name' => env('ADMIN_OWNER_NAME'),
        'email' => env('ADMIN_OWNER_EMAIL'),
        'password' => env('ADMIN_OWNER_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | OTP sender
    |--------------------------------------------------------------------------
    |
    | "log" writes codes to the application log (local only), "fake" keeps
    | them in memory (tests). Both are refused in production, so a real SMS
    | driver must be configured there before the app can send a code.
    |
    */

    'otp' => [
        'driver' => env('OTP_DRIVER', 'log'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Push sender
    |--------------------------------------------------------------------------
    |
    | "fcm" sends through the FCM HTTP v1 API with the service-account JSON
    | at "credentials". "log" writes a line per push (local only), "fake"
    | records them in memory (tests). Both are refused in production.
    |
    */

    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        'fcm' => [
            'project_id' => env('FCM_PROJECT_ID'),
            'credentials' => env('FCM_CREDENTIALS'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | App token idle expiry
    |--------------------------------------------------------------------------
    |
    | A Sanctum token stops working this many days after it was last used
    | (or created, if never used). Each use rolls the window forward.
    |
    */

    'token_idle_days' => 90,

    /*
    |--------------------------------------------------------------------------
    | Payments live
    |--------------------------------------------------------------------------
    |
    | While false, new cash-ins and cash-outs answer 503 PAYMENTS_NOT_LIVE and
    | the console shows today's cash-ins and cash-outs as 0, "Payments not
    | live"; reads, payout accounts and webhooks keep working (decision 0009,
    | Q3). Production refuses to boot live with the fake driver.
    |
    */

    'payments_live' => (bool) env('PAYMENTS_LIVE', false),

    /*
    |--------------------------------------------------------------------------
    | Payments gateway
    |--------------------------------------------------------------------------
    |
    | Only the fake driver exists until the provider's legal review is done
    | (golden rule 11); it is refused outside local, testing and staging. The
    | fake refuses to sign or verify webhooks with an empty secret.
    | fee_percent_tenths is the fake checkout's fee: 25 = 2.5 %.
    | settlement_overrides rehearses a settlement mismatch on staging: a ref
    | mapped to null drops it from the fake's report, to an int changes its
    | amount (centavos).
    |
    */

    'payments' => [
        'driver' => env('PAYMENTS_DRIVER', 'fake'),
        'fake' => [
            'webhook_secret' => env('FAKE_GATEWAY_WEBHOOK_SECRET', ''),
            'fee_percent_tenths' => 25,
            'settlement_overrides' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Comma-separated IPs or CIDRs of the load balancers in front of the app.
    | Empty trusts none, so X-Forwarded-For can't fake the client IP used by
    | the OTP rate limits.
    |
    */

    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Frontend origins
    |--------------------------------------------------------------------------
    |
    | Comma-separated origins (scheme://host[:port]) of the PWA. CORS,
    | Sanctum's stateful hosts and Reverb's allowed origins derive from it.
    | Production needs https:// hosts on the APP_URL host's parent domain.
    |
    */

    'frontend_urls' => FrontendOrigins::resolve(env('FRONTEND_URLS'), env('APP_ENV')),

    /*
    |--------------------------------------------------------------------------
    | Legal text versions
    |--------------------------------------------------------------------------
    |
    | The current Terms of Service, Privacy notice and ID/selfie consent
    | versions (decision 0012, Q5). The app shows the text and sends the
    | version back; only these are accepted. Bump one in the same release as
    | the new text in the app, never on its own.
    |
    */

    'legal' => [
        'terms_version' => '2026-12-01',
        'privacy_version' => '2026-12-01',
        'id_consent_version' => '2026-12-01',
    ],

    /*
    |--------------------------------------------------------------------------
    | Ops
    |--------------------------------------------------------------------------
    |
    | Backups run only when their off-site bucket and the maintenance account
    | are configured. The
    | maintenance connection is the second MySQL account used by the backup
    | dump and the retention commands; the app's own account never deletes
    | payment_webhooks rows (db:grants).
    |
    */

    'ops' => [
        'backups' => [
            'enabled' => (string) env('BACKUP_DISK_BUCKET', '') !== '' && (string) env('DB_MAINT_USERNAME', '') !== '',
        ],
        'maintenance_connection' => 'mysql_maintenance',
    ],

];
