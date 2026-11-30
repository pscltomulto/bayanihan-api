<?php

namespace App\Providers;

use App\Console\Commands\BackupRunCommand;
use App\Contracts\OtpSender;
use App\Enums\AdminAbility;
use App\Enums\PaymentProvider;
use App\Exceptions\Domain\TooManyRequests;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\ApplicationMessage;
use App\Models\ApplicationPhoto;
use App\Models\Barangay;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Device;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\FraudFlag;
use App\Models\LedgerEntry;
use App\Models\ModerationWord;
use App\Models\PaymentWebhook;
use App\Models\PayoutAccount;
use App\Models\PersonalAccessToken;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Models\Verification;
use App\Models\Wallet;
use App\Payments\PaymentGatewayManager;
use App\Services\Admin\AdminGate;
use App\Services\Otp\FakeOtpSender;
use App\Services\Otp\LogOtpSender;
use App\Services\OtpService;
use App\Services\Push\FakePushSender;
use App\Services\Push\FcmAccessToken;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Push\PushSender;
use App\Services\WalletService;
use App\Support\FrontendOrigins;
use App\Support\Observability\IdentifySentryUser;
use App\Support\Observability\PulseUsers;
use App\Support\Observability\RedactingLogManager;
use App\Support\Observability\ScrubbedFailedJobProvider;
use App\Support\Observability\ScrubbedJobRepository;
use App\Support\Observability\Scrubber;
use App\Support\Settings;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Pulse\Contracts\ResolvesUsers;
use Laravel\Pulse\Entry;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Pulse\Value;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use LogicException;
use MatanYadaev\EloquentSpatial\EloquentSpatial;
use MatanYadaev\EloquentSpatial\Enums\Srid;
use RuntimeException;
use Spatie\Backup\Commands\BackupCommand;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request or job, so the platform user id is looked up once.
        $this->app->scoped(WalletService::class);
        $this->app->singleton(PaymentGatewayManager::class);
        $this->app->bind(BackupCommand::class, BackupRunCommand::class);
        $this->app->singleton(ResolvesUsers::class, PulseUsers::class);
        $this->app->extend('log', fn (LogManager $manager) => RedactingLogManager::from($manager));
        Log::clearResolvedInstance('log');
        $this->app->singleton(JobRepository::class, ScrubbedJobRepository::class);
        $this->app->extend('queue.failer', fn (FailedJobProviderInterface $failer) => $failer instanceof DatabaseUuidFailedJobProvider
            ? new ScrubbedFailedJobProvider($this->app['db'], config('queue.failed.database'), config('queue.failed.table'))
            : $failer);

        // Checked when resolved, not at boot: the log and fake drivers must never
        // run in production, where codes would end up in the logs (decision 0003).
        $this->app->singleton(OtpSender::class, function (): OtpSender {
            $driver = config('bayanihan.otp.driver');

            $sender = match ($driver) {
                'log' => new LogOtpSender,
                'fake' => new FakeOtpSender,
                default => throw new InvalidArgumentException('Unknown OTP driver ['.(is_string($driver) ? $driver : gettype($driver)).'].'),
            };

            if ($this->app->isProduction()) {
                throw new RuntimeException("The [{$driver}] OTP driver is not allowed in production; configure an SMS driver.");
            }

            return $sender;
        });

        // Same rule as the OTP sender: only the fcm driver may run in production (decision 0006).
        $this->app->singleton(PushSender::class, function (): PushSender {
            $driver = config('bayanihan.push.driver');

            if ($driver === 'fcm') {
                $projectId = config('bayanihan.push.fcm.project_id');
                $credentials = config('bayanihan.push.fcm.credentials');

                if (! is_string($projectId) || $projectId === '' || ! is_string($credentials) || $credentials === '') {
                    throw new RuntimeException('The fcm push driver needs FCM_PROJECT_ID and FCM_CREDENTIALS.');
                }

                return new FcmPushSender($projectId, new FcmAccessToken($credentials));
            }

            $sender = match ($driver) {
                'log' => new LogPushSender,
                'fake' => new FakePushSender,
                default => throw new InvalidArgumentException('Unknown push driver ['.(is_string($driver) ? $driver : gettype($driver)).'].'),
            };

            if ($this->app->isProduction()) {
                throw new RuntimeException("The [{$driver}] push driver is not allowed in production; configure fcm.");
            }

            return $sender;
        });
    }

    /**
     * Without this a missing push setup only shows when the first notice fails
     * in a queue worker; failing the boot surfaces it at deploy.
     */
    private function guardProductionPush(): void
    {
        if (config('bayanihan.push.driver') !== 'fcm') {
            throw new RuntimeException('PUSH_DRIVER must be fcm in production.');
        }

        $credentials = config('bayanihan.push.fcm.credentials');

        if (! is_string($credentials) || ! is_file($credentials) || ! is_readable($credentials)) {
            throw new RuntimeException('FCM_CREDENTIALS must be a readable file in production.');
        }
    }

    /**
     * Behind a proxy with no trusted proxies every client shares the proxy's
     * address, so the per-address limiters become one global bucket; with no
     * APP_URL host the trusted-host check refuses every request.
     */
    private function guardProductionHosts(): void
    {
        if (config('bayanihan.trusted_proxies') === []) {
            throw new RuntimeException('TRUSTED_PROXIES must be set in production.');
        }

        $everyAddress = array_filter(
            config('bayanihan.trusted_proxies'),
            fn (string $proxy) => in_array($proxy, ['*', '**'], true) || str_ends_with($proxy, '/0'),
        );

        if ($everyAddress !== []) {
            throw new RuntimeException('TRUSTED_PROXIES must list the proxy addresses in production, not a wildcard.');
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            throw new RuntimeException('APP_URL must be an absolute URL with a host in production.');
        }
    }

    /**
     * The app session cookie is host-only on the API host, so the browser sends
     * it only when the app and the API are the same site: https hosts under the
     * API host's parent domain (decision 0011). Sessions must sit in Redis:
     * the database and file drivers collect garbage with the console's
     * 120-minute lifetime and would end 30-day app sessions early.
     */
    private function guardProductionFrontend(): void
    {
        $urls = config('bayanihan.frontend_urls');
        $apiHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $labels = explode('.', $apiHost);
        $parent = implode('.', array_slice($labels, 1));

        // No public suffix list here: a second-level suffix like com.ph is the common case to catch.
        if (count($labels) < 3 || (count($labels) === 3 && in_array($labels[1], ['com', 'net', 'org', 'edu', 'gov', 'mil', 'ngo', 'co', 'ac', 'i'], true))) {
            throw new RuntimeException('APP_URL must be a subdomain (e.g. https://api.example.ph) in production, so the app can share its parent domain.');
        }

        if (! is_array($urls) || $urls === []) {
            throw new RuntimeException('FRONTEND_URLS must list the app origins in production.');
        }

        foreach ($urls as $url) {
            $parts = is_string($url) ? parse_url($url) : false;
            $host = strtolower((string) ($parts['host'] ?? ''));

            $valid = is_array($parts)
                && ($parts['scheme'] ?? null) === 'https'
                && $host !== ''
                && ! str_contains($url, '*')
                && array_diff(array_keys($parts), ['scheme', 'host', 'port']) === []
                && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
                && $host !== 'localhost' && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.test')
                && $host !== $apiHost
                && ($host === $parent || str_ends_with($host, '.'.$parent));

            if (! $valid) {
                throw new RuntimeException('FRONTEND_URLS must list https:// app origins (no path) on the parent domain of the APP_URL host in production.');
            }
        }

        $frontendHosts = FrontendOrigins::hosts($urls);

        if (array_diff((array) config('reverb.apps.apps.0.allowed_origins'), $frontendHosts) !== []) {
            throw new RuntimeException('REVERB_ALLOWED_ORIGINS must be empty or list only FRONTEND_URLS hosts in production.');
        }

        if (config('session.secure') !== true) {
            throw new RuntimeException('SESSION_SECURE_COOKIE must be true in production.');
        }

        if (config('session.driver') !== 'redis') {
            throw new RuntimeException('SESSION_DRIVER must be redis in production.');
        }

        if (config('session.path') !== '/') {
            throw new RuntimeException('SESSION_PATH must be / in production: a __Host- cookie needs Path=/.');
        }

        if (filled(config('session.domain'))) {
            throw new RuntimeException('SESSION_DOMAIN must be empty in production: session cookies stay host-only.');
        }

        $appCookie = (string) config('session.app_cookie');

        // __Host- makes the browser refuse the cookie unless it is Secure, host-only and on /, so a sibling subdomain can't plant one.
        if ($appCookie === config('session.cookie') || ! str_starts_with($appCookie, '__Host-')) {
            throw new RuntimeException('APP_SESSION_COOKIE must start with __Host- and differ from the console cookie in production.');
        }
    }

    /**
     * Live payments on the fake driver would let anyone buy real points with fake money.
     */
    private function guardProductionPayments(): void
    {
        if (config('bayanihan.payments_live') && config('bayanihan.payments.driver') === PaymentProvider::Fake->value) {
            throw new LogicException('PAYMENTS_LIVE needs a real payments driver in production; the fake driver is for local, testing and staging.');
        }
    }

    /**
     * Without a password the archive would hold every phone number and ledger
     * row unencrypted in a bucket outside our control.
     */
    private function guardProductionBackups(): void
    {
        $password = config('backup.backup.password');

        if (config('bayanihan.ops.backups.enabled') && (! is_string($password) || $password === '')) {
            throw new RuntimeException('BACKUP_ARCHIVE_PASSWORD must be set in production when backups are enabled.');
        }
    }

    /**
     * Horizon and Pulse (decision 0010, Q3, Q10). The dashboards poll every
     * few seconds, hence their own budget. Pulse's Livewire update route gets
     * the same stack as the dashboard, and Pulse stores no entry the Scrubber
     * would change.
     */
    private function bootOpsPages(): void
    {
        RateLimiter::for('ops-pages', fn (Request $request) => Limit::perMinute(120)->by('ops-pages:'.$request->user('admin')?->getAuthIdentifier()));
        Gate::define('viewPulse', fn ($staff = null) => $staff instanceof AdminUser && $this->app->make(AdminGate::class)->allows($staff, AdminAbility::OpsView));
        Livewire::setUpdateRoute(fn ($handle, string $path) => Route::post($path, $handle)->middleware((array) config('pulse.middleware')));
        Pulse::filter(fn (Entry|Value $entry): bool => Scrubber::scrubString($entry->key) === $entry->key);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction() && config('app.debug')) {
            throw new RuntimeException('APP_DEBUG must be false in production.');
        }

        if ($this->app->isProduction()) {
            $this->guardProductionPush();
            $this->guardProductionHosts();
            $this->guardProductionPayments();
            $this->guardProductionBackups();
            $this->guardProductionFrontend();

            if (! filled(config('sentry.dsn'))) {
                Log::warning('SENTRY_LARAVEL_DSN is not set: errors are written to the logs only.');
            }

            // TLS ends at the proxy, so the request scheme can read http; links must still be https.
            URL::forceScheme('https');
        }

        // Signed and absolute URLs take their host from APP_URL, never from the request's Host header.
        URL::forceRootUrl((string) config('app.url'));

        // Read here rather than in bootstrap/app.php so it works with a cached config.
        if (($proxies = config('bayanihan.trusted_proxies')) !== []) {
            TrustProxies::at($proxies);
        }

        RateLimiter::for('photo-uploads', fn (Request $request) => Limit::perHour(10)->by('photo:'.$request->user()?->getAuthIdentifier()));
        // Posts and cancels share one budget; refused and blocked posts count too, so the word list can't be probed.
        RateLimiter::for('task-writes', fn (Request $request) => Limit::perHour(20)->by('task-writes:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('task-quotes', fn (Request $request) => Limit::perMinute(60)->by('task-quotes:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('feed', fn (Request $request) => Limit::perMinute(120)->by('feed:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('task-photo-uploads', fn (Request $request) => Limit::perHour(30)->by('task-photo:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('applications', fn (Request $request) => Limit::perHour(20)->by('applications:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('application-messages', fn (Request $request) => Limit::perHour(30)->by('application-messages:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('application-decisions', fn (Request $request) => Limit::perHour(60)->by('application-decisions:'.$request->user()?->getAuthIdentifier()));
        // The photo route has no user, so the limit is per application and address.
        RateLimiter::for('application-photos', function (Request $request) {
            $application = $request->route('application');

            return Limit::perMinute(60)->by('application-photos:'.($application instanceof Application ? $application->ulid : (string) $application).'|'.$request->ip());
        });
        RateLimiter::for('task-work', fn (Request $request) => Limit::perHour(30)->by('task-work:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('chat-messages', fn (Request $request) => Limit::perMinute(30)->by('chat-messages:'.$request->user()?->getAuthIdentifier())
            ->response(fn (Request $request, array $headers) => throw new TooManyRequests('chat_text', $headers)));
        RateLimiter::for('chat-images', fn (Request $request) => $request->hasFile('image')
            ? Limit::perHour(20)->by('chat-images:'.$request->user()?->getAuthIdentifier())
                ->response(fn (Request $request, array $headers) => throw new TooManyRequests('chat_photo', $headers))
            : Limit::none());
        RateLimiter::for('chat-reads', fn (Request $request) => Limit::perMinute(120)->by('chat-reads:'.$request->user()?->getAuthIdentifier()));
        // The signed work and chat photo routes have no user, so the limit is per task and address.
        RateLimiter::for('work-photos', function (Request $request) {
            $task = $request->route('task');

            return Limit::perMinute(60)->by('work-photos:'.($task instanceof Task ? $task->ulid : (string) $task).'|'.$request->ip());
        });
        RateLimiter::for('wallet-reads', fn (Request $request) => Limit::perMinute(60)->by('wallet-reads:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('cash-ins', fn (Request $request) => Limit::perHour(10)->by('cash-ins:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('cash-outs', fn (Request $request) => Limit::perHour(5)->by('cash-outs:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('fake-checkout', fn (Request $request) => Limit::perMinute(30)->by('fake-checkout:'.$request->ip()));
        RateLimiter::for('payment-webhooks', fn (Request $request) => [Limit::perMinute(300)->by('payment-webhooks:'.$request->ip())]);
        RateLimiter::for('payout-accounts', fn (Request $request) => Limit::perDay(10)->by('payout-accounts:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('notification-reads', fn (Request $request) => Limit::perMinute(60)->by('notification-reads:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('ratings', fn (Request $request) => [Limit::perHour(20)->by('ratings:'.$request->user()?->getAuthIdentifier())]);
        RateLimiter::for('disputes', fn (Request $request) => [Limit::perHour(20)->by('disputes:'.$request->user()?->getAuthIdentifier())]);
        RateLimiter::for('reports', fn (Request $request) => [
            Limit::perHour(10)->by('reports-hour:'.$request->user()?->getAuthIdentifier()),
            Limit::perDay(30)->by('reports-day:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(100)->by('reports-ip:'.$request->ip()),
        ]);
        // The signed evidence route has no user, so the limit is per dispute and address.
        RateLimiter::for('dispute-photos', function (Request $request) {
            $dispute = $request->route('dispute');

            return Limit::perMinute(60)->by('dispute-photos:'.($dispute instanceof Dispute ? $dispute->ulid : (string) $dispute).'|'.$request->ip());
        });
        RateLimiter::for('admin-id-images', fn (Request $request) => Limit::perMinute(30)->by('admin-id-images:'.$request->user('admin')?->getAuthIdentifier()));
        RateLimiter::for('admin-work-photos', fn (Request $request) => Limit::perMinute(60)->by('admin-work-photos:'.$request->user('admin')?->getAuthIdentifier()));
        RateLimiter::for('admin-user-pages', fn (Request $request) => Limit::perMinute(60)->by('admin-user-pages:'.$request->user('admin')?->getAuthIdentifier()));
        RateLimiter::for('admin-settlements', fn (Request $request) => Limit::perMinute(30)->by('admin-settlements:'.$request->user('admin')?->getAuthIdentifier()));
        RateLimiter::for('verification-submissions', fn (Request $request) => Limit::perDay(3)->by('verification:'.$request->user()?->getAuthIdentifier()));
        // Many phones share one carrier NAT address; health checks nothing, so its budget is generous.
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(300)->by('health:'.OtpService::ipBucket((string) $request->ip())));
        RateLimiter::for('auth-csrf', fn (Request $request) => Limit::perMinute(120)->by('auth-csrf:'.OtpService::ipBucket((string) $request->ip())));
        RateLimiter::for('auth-tokens', fn (Request $request) => Limit::perMinute(10)->by('auth-tokens:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('api-reads', fn (Request $request) => Limit::perMinute(120)->by('api-reads:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('profile-reads', fn (Request $request) => Limit::perMinute(60)->by('profile-reads:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('profile-writes', fn (Request $request) => Limit::perHour(30)->by('profile-writes:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('devices', fn (Request $request) => Limit::perHour(10)->by('devices:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('broadcast-auth', fn (Request $request) => Limit::perMinute(60)->by('broadcast-auth:'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('admin-requests', function (Request $request) {
            $staffId = $request->user('admin')?->getAuthIdentifier();

            return Limit::perMinute(300)->by($staffId !== null ? 'admin-requests:staff:'.$staffId : 'admin-requests:ip:'.$request->ip());
        });

        foreach (AdminAbility::cases() as $ability) {
            Gate::define("admin.{$ability->value}", fn (mixed $staff) => $staff instanceof AdminUser && $this->app->make(AdminGate::class)->allows($staff, $ability));
        }

        $this->bootOpsPages();

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // App tokens expire after token_idle_days without use; each use rolls the window (decision 0003).
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $lastUsed = $token->last_used_at ?? $token->created_at;

            return $isValid && $lastUsed !== null
                && $lastUsed->gt(now()->subDays((int) config('bayanihan.token_idle_days')));
        });

        // Long-lived queue workers re-check the settings version stamp once per job.
        Event::listen(JobProcessing::class, fn () => Settings::revalidate());

        Event::listen([Authenticated::class, TokenAuthenticated::class], IdentifySentryUser::class);

        // Every geometry column is POINT SRID 4326; a Point built without an SRID gets it too.
        EloquentSpatial::setDefaultSrid(Srid::WGS84);

        // Models allow mass assignment of client/admin-editable fields only. Outside
        // production, filling any other attribute throws instead of being dropped.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Short, stable type names in polymorphic columns (reports.reportable_type,
        // admin_logs.subject_type, notifications, personal_access_tokens) instead of class names.
        // Every model that can be an admin_logs subject or a report target is listed.
        // Settings have a string key: their logs use subject_type 'setting' and a null
        // subject_id, with the key in before/after (decision 0001 #11).
        Relation::enforceMorphMap([
            'user' => User::class,
            'admin_user' => AdminUser::class,
            'admin_log' => AdminLog::class,
            'task' => Task::class,
            'task_location' => TaskLocation::class,
            'task_photo' => TaskPhoto::class,
            'application' => Application::class,
            'application_message' => ApplicationMessage::class,
            'application_photo' => ApplicationPhoto::class,
            'chat_message' => ChatMessage::class,
            'rating' => Rating::class,
            'dispute' => Dispute::class,
            'dispute_evidence' => DisputeEvidence::class,
            'report' => Report::class,
            'verification' => Verification::class,
            'payout_account' => PayoutAccount::class,
            'cash_in' => CashIn::class,
            'cash_out' => CashOut::class,
            'payment_webhook' => PaymentWebhook::class,
            'wallet' => Wallet::class,
            'ledger_entry' => LedgerEntry::class,
            'setting' => Setting::class,
            'category' => Category::class,
            'barangay' => Barangay::class,
            'moderation_word' => ModerationWord::class,
            'device' => Device::class,
            'fraud_flag' => FraudFlag::class,
        ]);
    }
}
