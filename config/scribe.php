<?php

use App\Http\Middleware\AddAdminSecurityHeaders;
use App\Http\Middleware\EndIdleAdminSession;
use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTwoFactor;
use Knuckles\Scribe\Config\AuthIn;
use Knuckles\Scribe\Config\Defaults;
use Knuckles\Scribe\Extracting\Strategies;

use function Knuckles\Scribe\Config\removeStrategies;

// Scribe is a dev dependency; skip this file when it is not installed (composer install --no-dev).
if (! class_exists(Defaults::class)) {
    return [];
}

// Only the most common configs are shown. See the https://scribe.knuckles.wtf/laravel/reference/config for all.

return [
    // The HTML <title> for the generated documentation.
    'title' => 'Bayanihan API',

    // A short description of your API. Will be included in the docs webpage, Postman collection and OpenAPI spec.
    'description' => '',

    // Text to place in the "Introduction" section, right after the `description`. Markdown and HTML are supported.
    'intro_text' => <<<'INTRO'
            The JSON API behind the Bayanihan app: neighbours in Dumaguete post everyday tasks with a points reward held in escrow, verified locals apply, and the worker is paid in points (1 point = ₱1) once the poster confirms.

            <h3>Signing in</h3>
            Request a code with <code>POST /api/v1/auth/otp/request</code>, then exchange it with <code>POST /api/v1/auth/otp/verify</code>. Send the returned token on every other call as <code>Authorization: Bearer {token}</code>. Tokens expire after a stretch without use.

            The web app (on an origin in <code>FRONTEND_URLS</code>) gets no token: it signs in on a session cookie. It calls <code>GET /api/v1/auth/csrf</code> first, keeps the <code>csrf_token</code> in memory and sends it as <code>X-CSRF-TOKEN</code> on every POST, PUT, PATCH and DELETE, with <code>credentials: 'include'</code>. The code check answers <code>{is_new, csrf_token, user}</code> and starts the session; use the new <code>csrf_token</code> from then on. A missing or wrong token is a 419 <code>PAGE_EXPIRED</code>. Before sign-in the session lasts 120 minutes; signed in, it ends after 30 days without a request. A 401 on a session means it has ended: call <code>GET /api/v1/auth/csrf</code> again before signing in. The web app is the only browser client; it can't register push devices yet (403 <code>WEB_PUSH_NOT_AVAILABLE</code>). Real-time sockets must come from a web app origin.

            <h3>Terms and Privacy consent</h3>
            <code>user.consent</code> (in the sign-in answer and on <code>GET /api/v1/me</code>) gives the current Terms of Service and Privacy notice versions and whether the user still has to accept them. Show the "Before you start" screen whenever <code>consent.required</code> is true, not only for a new account, and record the acceptance with <code>POST /api/v1/me/consents</code> and the versions shown. Until then every write answers 403 <code>CONSENT_REQUIRED</code>; reads, sign-out and the consent call stay open. Declining records nothing: sign out. <code>POST /api/v1/me/verification</code> also needs the ID and selfie consent version in <code>id_consent_version</code>. A 422 on a version means the text changed: reload it.

            <h3>Headers</h3>
            Send <code>Accept: application/json</code> on every request, and <code>Content-Type: application/json</code> with a JSON body (multipart for photo uploads).

            <h3>Errors</h3>
            Every error has the same shape: <code>{"message": "...", "code": "SNAKE_CASE_CODE", "errors": {...}}</code>. Branch on <code>"code"</code>, show <code>message</code>. Validation fails with 422, a missing or expired token with 401, a forbidden action with 403, an unknown ulid with 404, an action the task's current state doesn't allow with 409.

            <h3>Idempotency-Key</h3>
            Posting a task, cash-ins and cash-outs need an <code>Idempotency-Key</code> header (8 to 64 letters, digits, dashes or underscores). Retrying with the same key and the same body returns the first result instead of acting twice; the same key with a different body is a 409 <code>IDEMPOTENCY_CONFLICT</code>.

            <h3>Paging</h3>
            Lists use cursor pagination: follow <code>links.next</code> (or send <code>cursor</code> from <code>meta.next_cursor</code>) until it is null. The two reference lists (<code>GET /api/v1/barangays</code>, <code>GET /api/v1/categories</code>) are the exception: the whole active list in one answer, with an <code>ETag</code> to send back in <code>If-None-Match</code> for a 304.

            <h3>Route keys</h3>
            Users, tasks, applications, disputes, cash-ins and cash-outs are addressed by their 26-character ulid, never a numeric id.

            <h3>Rate limits</h3>
            Every route is rate limited, per signed-in user (per address before sign-in). Over the limit the answer is 429 with code <code>TOO_MANY_REQUESTS</code> (or <code>OTP_LOCKED</code>), a <code>Retry-After</code> header in whole seconds and the same number in <code>errors.retry_after</code>. Chat limits also name themselves in <code>errors.limit</code>: <code>chat_text</code> or <code>chat_photo</code>.

            | Routes | Limit |
            | --- | --- |
            | Health check | 300 a minute per address |
            | CSRF token (web app) | 120 a minute per address |
            | Sign-in code request and check | per phone, per address and overall, set by the operator |
            | Sign out, sign out everywhere | 10 a minute |
            | My profile, tasks, jobs, applications, notifications; task, application, chat and dispute reads | 120 a minute together |
            | Other users' profiles and ratings | 60 a minute |
            | Profile and skills changes | 30 an hour |
            | Device registration | 10 an hour |
            | Chat channel authorisation | 60 a minute |
            | Task feed / fee quote | 120 / 60 a minute |
            | Posting and cancelling tasks | 20 an hour |
            | Applying / application decisions / application messages | 20 / 60 / 30 an hour |
            | Start, proof, confirm, cancel requests | 30 an hour |
            | Chat messages / chat images / read marker | 30 a minute / 20 an hour / 120 a minute |
            | Profile / task / ID photos | 10 an hour / 30 an hour / 3 a day |
            | Ratings / disputes / reports | 20 an hour / 20 an hour / 10 an hour and 30 a day, and 100 an hour per address |
            | Wallet reads / cash-ins / cash-outs / payout accounts | 60 a minute / 10 an hour / 5 an hour / 10 a day |
            | Signed photo links | 60 a minute per photo and address |
        INTRO,

    // The base URL displayed in the docs.
    // If you're using `laravel` type, you can set this to a dynamic string, like '{{ config("app.tenant_url") }}' to get a dynamic base URL.
    // The committed docs/api/ files carry it, so the default is a reserved .test host, never a developer's machine.
    'base_url' => env('SCRIBE_BASE_URL', 'https://api.example.test'),

    // Routes to include in the docs
    'routes' => [
        [
            'match' => [
                // Match only routes whose paths match this pattern (use * as a wildcard to match any characters). Example: 'users/*'.
                'prefixes' => ['api/v1/*'],

                // Match only routes whose domains match this pattern (use * as a wildcard to match any characters). Example: 'api.*'.
                'domains' => ['*'],
            ],

            // Include these routes even if they did not match the rules above.
            'include' => [
                // 'users.index', 'POST /new', '/auth/*'
            ],

            // Exclude these routes even if they matched the rules above.
            'exclude' => [
                // 'GET /health', 'admin.*'
            ],
        ],
    ],

    // The type of documentation output to generate.
    // - "static" will generate a static HTMl page in the /public/docs folder,
    // - "laravel" will generate the documentation as a Blade view, so you can add routing and authentication.
    // - "external_static" and "external_laravel" do the same as above, but pass the OpenAPI spec as a URL to an external UI template
    'type' => 'laravel',

    // See https://scribe.knuckles.wtf/laravel/reference/config#theme for supported options
    'theme' => 'default',

    'static' => [
        // HTML documentation, assets and Postman collection will be generated to this folder.
        // Source Markdown will still be in resources/docs.
        'output_path' => 'public/docs',
    ],

    'laravel' => [
        // Whether to automatically create a docs route for you to view your generated docs. You can still set up routing manually.
        // Only on local, staging and testing, whatever SCRIBE_ADD_ROUTES says (decision 0010, Q6).
        'add_routes' => in_array(env('APP_ENV'), ['local', 'staging', 'testing'], true) && (bool) env('SCRIBE_ADD_ROUTES', true),

        // URL path to use for the docs endpoint (if `add_routes` is true).
        // By default, `/docs` opens the HTML page, `/docs.postman` opens the Postman collection, and `/docs.openapi` the OpenAPI spec.
        'docs_url' => '/docs',

        // Directory within `public` in which to store CSS and JS assets.
        // By default, assets are stored in `public/vendor/scribe`.
        // If set, assets will be stored in `public/{{assets_directory}}`
        'assets_directory' => null,

        // Middleware to attach to the docs endpoint (if `add_routes` is true).
        'middleware' => [AddAdminSecurityHeaders::class, 'web', EndIdleAdminSession::class, EnsureAdminActive::class, 'auth:admin', RequirePasswordChange::class, RequireTwoFactor::class, 'throttle:admin-requests'],
    ],

    'external' => [
        'html_attributes' => [],
    ],

    'try_it_out' => [
        // Add a Try It Out button to your endpoints so consumers can test endpoints right from their browser.
        // Don't forget to enable CORS headers for your endpoints.
        // Off: it needs an inline script and lodash from a CDN, which the console CSP on /docs refuses (decision 0010, K3).
        'enabled' => false,

        // The base URL to use in the API tester. Leave as null to be the same as the displayed URL (`scribe.base_url`).
        'base_url' => null,

        // [Laravel Sanctum] Fetch a CSRF token before each request, and add it as an X-XSRF-TOKEN header.
        'use_csrf' => false,

        // The URL to fetch the CSRF token from (if `use_csrf` is true).
        'csrf_url' => '/sanctum/csrf-cookie',
    ],

    // How is your API authenticated? This information will be used in the displayed docs, generated examples and response calls.
    'auth' => [
        // Set this to true if ANY endpoints in your API use authentication.
        'enabled' => true,

        // Set this to true if your API should be authenticated by default. If so, you must also set `enabled` (above) to true.
        // You can then use @unauthenticated or @authenticated on individual endpoints to change their status from the default.
        'default' => false,

        // Where is the auth value meant to be sent in a request?
        'in' => AuthIn::BEARER->value,

        // The name of the auth parameter (e.g. token, key, apiKey) or header (e.g. Authorization, Api-Key).
        'name' => 'key',

        // The value of the parameter to be used by Scribe to authenticate response calls.
        // This will NOT be included in the generated documentation. If empty, Scribe will use a random value.
        'use_value' => env('SCRIBE_AUTH_KEY'),

        // Placeholder your users will see for the auth parameter in the example requests.
        // Set this to null if you want Scribe to use a random value as placeholder instead.
        'placeholder' => '{YOUR_TOKEN}',

        // Any extra authentication-related info for your users. Markdown and HTML are supported.
        'extra_info' => 'Sign in with <code>POST /api/v1/auth/otp/request</code> and <code>POST /api/v1/auth/otp/verify</code>; send the returned <code>bayn_…</code> token as <code>Authorization: Bearer</code>. The web app uses its session cookie and <code>X-CSRF-TOKEN</code> from <code>GET /api/v1/auth/csrf</code> instead.',
    ],

    // Example requests for each endpoint will be shown in each of these languages.
    // Supported options are: bash, javascript, php, python
    // To add a language of your own, see https://scribe.knuckles.wtf/laravel/advanced/example-requests
    // Note: does not work for `external` docs types
    'example_languages' => [
        'bash',
        'javascript',
    ],

    // Generate a Postman collection (v2.1.0) in addition to HTML docs.
    // For 'static' docs, the collection will be generated to public/docs/collection.json.
    // For 'laravel' docs, it will be generated to storage/app/scribe/collection.json.
    // Setting `laravel.add_routes` to true (above) will also add a route for the collection.
    'postman' => [
        'enabled' => true,

        // A fixed id keeps docs:publish deterministic and lets a re-import replace the collection in Postman.
        'overrides' => [
            'info._postman_id' => '455bde89-3795-4ec2-9c8b-d5797c4d5399',
        ],
    ],

    // Generate an OpenAPI spec in addition to docs webpage.
    // For 'static' docs, the collection will be generated to public/docs/openapi.yaml.
    // For 'laravel' docs, it will be generated to storage/app/scribe/openapi.yaml.
    // Setting `laravel.add_routes` to true (above) will also add a route for the spec.
    'openapi' => [
        'enabled' => true,

        // The OpenAPI spec version to generate. Supported versions: '3.0.3', '3.1.0'.
        // OpenAPI 3.1 is more compatible with JSON Schema and is becoming the dominant version.
        // See https://spec.openapis.org/oas/v3.1.0 for details on 3.1 changes.
        'version' => '3.0.3',

        'overrides' => [
            // 'info.version' => '2.0.0',
        ],

        // Additional generators to use when generating the OpenAPI spec.
        // Should extend `Knuckles\Scribe\Writing\OpenApiSpecGenerators\OpenApiGenerator`.
        'generators' => [],
    ],

    'groups' => [
        // Endpoints which don't have a @group will be placed in this default group.
        'default' => 'Endpoints',

        // By default, Scribe will sort groups alphabetically, and endpoints in the order their routes are defined.
        // You can override this by listing the groups, subgroups and endpoints here in the order you want them.
        // See https://scribe.knuckles.wtf/blog/laravel-v4#easier-sorting and https://scribe.knuckles.wtf/laravel/reference/config#order for details
        // Note: does not work for `external` docs types
        'order' => [],
    ],

    // Custom logo path. This will be used as the value of the src attribute for the <img> tag,
    // so make sure it points to an accessible URL or path. Set to false to not use a logo.
    // For example, if your logo is in public/img:
    // - 'logo' => '../img/logo.png' // for `static` type (output folder is public/docs)
    // - 'logo' => 'img/logo.png' // for `laravel` type
    'logo' => false,

    // Customize the "Last updated" value displayed in the docs by specifying tokens and formats.
    // Examples:
    // - {date:F j Y} => March 28, 2022
    // - {git:short} => Short hash of the last Git commit
    // Available tokens are `{date:<format>}` and `{git:<format>}`.
    // The format you pass to `date` will be passed to PHP's `date()` function.
    // The format you pass to `git` can be either "short" or "long".
    // Note: does not work for `external` docs types
    'last_updated' => 'Last updated: {date:F j, Y}',

    'examples' => [
        // Set this to any number to generate the same example values for parameters on each run,
        'faker_seed' => 1234,

        // With API resources and transformers, Scribe tries to generate example models to use in your API responses.
        // By default, Scribe will try the model's factory, and if that fails, try fetching the first from the database.
        // You can reorder or remove strategies here.
        'models_source' => ['factoryCreate', 'factoryMake', 'databaseFirst'],
    ],

    // The strategies Scribe will use to extract information about your routes at each stage.
    // Use configureStrategy() to specify settings for a strategy in the list.
    // Use removeStrategies() to remove an included strategy.
    'strategies' => [
        'metadata' => [
            ...Defaults::METADATA_STRATEGIES,
        ],
        'headers' => [
            ...Defaults::HEADERS_STRATEGIES,
            Strategies\StaticData::withSettings(data: [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]),
        ],
        'urlParameters' => [
            ...Defaults::URL_PARAMETERS_STRATEGIES,
        ],
        'queryParameters' => [
            ...Defaults::QUERY_PARAMETERS_STRATEGIES,
        ],
        'bodyParameters' => [
            ...Defaults::BODY_PARAMETERS_STRATEGIES,
        ],
        // Every endpoint carries hand-written @response examples; the docs never call the app.
        'responses' => removeStrategies(Defaults::RESPONSES_STRATEGIES, [Strategies\Responses\ResponseCalls::class]),
        'responseFields' => [
            ...Defaults::RESPONSE_FIELDS_STRATEGIES,
        ],
    ],

    // For response calls, API resource responses and transformer responses,
    // Scribe will try to start database transactions, so no changes are persisted to your database.
    // Tell Scribe which connections should be transacted here. If you only use one db connection, you can leave this as is.
    'database_connections_to_transact' => [config('database.default')],

    'fractal' => [
        // If you are using a custom serializer with league/fractal, you can specify it here.
        'serializer' => null,
    ],
];
