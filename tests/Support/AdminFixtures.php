<?php

namespace Tests\Support;

use App\Enums\AdminRole;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

/**
 * Test-only setup for the Phase 8 admin console tests.
 *
 * ROLE_MATRIX is the owner-approved role × ability table (plan Q5), written
 * out by hand: it is never read from AdminAbility or AdminRole::can, so the
 * tests stay independent of the code they check. Keys are the AdminAbility
 * backing values.
 *
 * A signed-in staff member is simulated the way a browser is: the admin
 * guard's session key holds their id and the guards are forgotten before
 * every request, so each request re-reads the admin_users row (a staff
 * member deactivated or demoted mid-session is seen on the next request).
 *
 * Console contract these helpers encode (decided in the 8a test pass):
 * - a domain refusal (any DomainException except 403 ones) answers a redirect
 *   back; the next page carries props.flash.error = {code, message};
 * - a success answers a redirect back with props.flash.success (a string);
 * - a role refusal answers 403 with the Admin/Error page, props.status 403,
 *   props.code FORBIDDEN; a self-action refusal the same page with code
 *   ADMIN_SELF_ACTION;
 * - a request without a confirmed 2FA redirects to /admin/two-factor/setup;
 *   an inactive staff member is signed out and redirected to /admin/login.
 */
final class AdminFixtures
{
    public const PASSWORD = 'Tamang-Password-2026';

    public const SETUP_URL = '/admin/two-factor/setup';

    public const LOGIN_URL = '/admin/login';

    /** Every ability with the roles that hold it (owner, admin, moderator). */
    public const ROLE_MATRIX = [
        'dashboard' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'verifications.review' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'disputes.view' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'disputes.resolve' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'reports.moderate' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'users.view' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'users.warn' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'users.suspend' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'users.reset_tier' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'users.note' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'tasks.remove' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'money.view' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'adjustments.request' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'adjustments.approve' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'fraud.manage' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'payouts.manage' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'settings.view' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'settings.edit' => ['owner' => true, 'admin' => false, 'moderator' => false],
        'moderation_words.edit' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'reference_data.edit' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'staff.manage' => ['owner' => true, 'admin' => false, 'moderator' => false],
        'logs.view' => ['owner' => true, 'admin' => true, 'moderator' => true],
        'logs.view_all' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'ops.view' => ['owner' => true, 'admin' => true, 'moderator' => false],
        'ops.manage' => ['owner' => true, 'admin' => false, 'moderator' => false],
    ];

    /** Keys that must never reach a console page, whoever views it. */
    public const SECRET_KEYS = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'ip'];

    /** Keys that carry money; absent from every page a moderator receives. */
    public const MONEY_KEYS = ['wallet', 'ledger', 'escrow_points', 'cash_ins_today', 'cash_outs_today', 'failed_payouts'];

    public const ROLES = ['owner', 'admin', 'moderator'];

    /**
     * @return list<string> the abilities the role holds, per ROLE_MATRIX
     */
    public static function abilitiesOf(string $role): array
    {
        return array_keys(array_filter(self::ROLE_MATRIX, fn (array $roles) => $roles[$role]));
    }

    public static function may(string $role, string $ability): bool
    {
        return self::ROLE_MATRIX[$ability][$role] ?? throw new \InvalidArgumentException("Unknown ability [{$ability}].");
    }

    // --- staff --------------------------------------------------------------------------

    /**
     * A staff member with a known password. With $twoFactor the TOTP secret is enabled
     * through Fortify's own action and confirmed, the way the setup page leaves it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function staff(string|AdminRole $role = 'admin', ?User $linked = null, bool $twoFactor = true, bool $active = true, array $attributes = []): AdminUser
    {
        $staff = AdminUser::factory()->create($attributes + [
            'role' => $role instanceof AdminRole ? $role : AdminRole::from($role),
            'password' => self::PASSWORD,
            'linked_user_id' => $linked?->id,
            'active' => $active,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'password_changed_at' => now(),
        ]);

        if ($twoFactor) {
            self::enableTwoFactor($staff);
        }

        return $staff->fresh();
    }

    public static function enableTwoFactor(AdminUser $staff, bool $confirmed = true): void
    {
        app(EnableTwoFactorAuthentication::class)($staff);

        if ($confirmed) {
            $staff->forceFill(['two_factor_confirmed_at' => now()])->save();
        }
    }

    /**
     * The plain TOTP secret. Fortify stores encrypt(secret); the model may add its own cast on top.
     */
    public static function secret(AdminUser $staff): string
    {
        return decrypt((string) $staff->fresh()->two_factor_secret);
    }

    public static function totp(AdminUser $staff): string
    {
        return app(Google2FA::class)->getCurrentOtp(self::secret($staff));
    }

    /**
     * A six-digit code that is not one of the codes valid in the current window.
     */
    public static function wrongTotp(AdminUser $staff): string
    {
        $engine = app(Google2FA::class);
        $secret = self::secret($staff);
        $candidate = 0;

        while ($engine->verifyKey($secret, sprintf('%06d', $candidate))) {
            $candidate++;
        }

        return sprintf('%06d', $candidate);
    }

    /**
     * @return list<string>
     */
    public static function recoveryCodes(AdminUser $staff): array
    {
        return $staff->fresh()->recoveryCodes();
    }

    // --- sessions and requests -----------------------------------------------------------

    public static function guardKey(): string
    {
        return app('auth')->guard('admin')->getName();
    }

    /**
     * A signed-in console session for the staff member (as after a full sign-in).
     * Switching to another staff member starts their own idle clock, as their own
     * browser session would; the test session is otherwise shared.
     */
    public static function actingAs(AdminUser $staff): void
    {
        app('auth')->forgetGuards();

        if (session()->get(self::guardKey()) !== $staff->id) {
            session()->forget('admin.last_seen_at');
        }

        test()->withSession([self::guardKey() => $staff->id]);
    }

    /**
     * The session confirmed the staff member's password just now (Fortify's
     * confirm-password step), as the step-up routes require.
     */
    public static function confirmPassword(): void
    {
        test()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    }

    public static function signOut(): void
    {
        app('auth')->forgetGuards();
        session()->forget(self::guardKey());
    }

    /**
     * GET as the staff member (or the current session when null).
     */
    public static function get(?AdminUser $staff, string $uri): TestResponse
    {
        if ($staff !== null) {
            self::actingAs($staff);
        }

        app('auth')->forgetGuards();

        return test()->get($uri);
    }

    /**
     * POST from $from (the page a redirect back returns to) as the staff member.
     *
     * @param  array<string, mixed>  $data
     */
    public static function post(?AdminUser $staff, string $uri, array $data = [], string $from = '/admin'): TestResponse
    {
        if ($staff !== null) {
            self::actingAs($staff);
        }

        app('auth')->forgetGuards();

        return test()->from($from)->post($uri, $data);
    }

    /**
     * Any write method (POST, PUT, DELETE) from $from as the staff member.
     *
     * @param  array<string, mixed>  $data
     */
    public static function send(?AdminUser $staff, string $method, string $uri, array $data = [], string $from = '/admin'): TestResponse
    {
        if ($staff !== null) {
            self::actingAs($staff);
        }

        app('auth')->forgetGuards();

        return test()->from($from)->call(strtoupper($method), $uri, $data);
    }

    /**
     * Password sign-in, then the TOTP challenge when the staff member has confirmed 2FA.
     */
    public static function signIn(AdminUser $staff, string $password = self::PASSWORD): TestResponse
    {
        app('auth')->forgetGuards();
        $response = test()->post(self::LOGIN_URL, ['email' => $staff->email, 'password' => $password]);

        if ($staff->fresh()->two_factor_confirmed_at === null) {
            return $response;
        }

        $response->assertRedirect('/admin/two-factor-challenge');
        app('auth')->forgetGuards();

        return test()->post('/admin/two-factor-challenge', ['code' => self::totp($staff)]);
    }

    public static function signedInId(): ?int
    {
        app('auth')->forgetGuards();
        $id = session(self::guardKey());

        return $id === null ? null : (int) $id;
    }

    // --- pages --------------------------------------------------------------------------

    /**
     * @return array<string, mixed> the Inertia page (component, props, url, ...)
     */
    public static function page(TestResponse $response): array
    {
        $response->assertViewHas('page');

        return json_decode((string) json_encode($response->viewData('page')), true);
    }

    /**
     * @return array<string, mixed>
     */
    public static function props(TestResponse $response): array
    {
        return self::page($response)['props'];
    }

    public static function component(TestResponse $response): string
    {
        return self::page($response)['component'];
    }

    /**
     * The page props as JSON text, for leak scans.
     */
    public static function propsJson(TestResponse $response): string
    {
        return (string) json_encode(self::props($response), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A list prop, whether sent as a plain list or as a cursor page {data, ...}.
     *
     * @param  array<string, mixed>  $props
     * @return list<array<string, mixed>>
     */
    public static function listOf(array $props, string $key): array
    {
        expect($props)->toHaveKey($key);
        $value = $props[$key];

        return array_is_list($value) ? $value : $value['data'];
    }

    public static function assertPage(TestResponse $response, string $component): void
    {
        $response->assertOk();
        expect(self::component($response))->toBe($component);
    }

    /**
     * The page has none of the keys at any depth.
     *
     * @param  list<string>  $keys
     */
    public static function assertNoKeys(TestResponse $response, array $keys): void
    {
        ApplicationFixtures::assertNoKeys(self::props($response), $keys);
    }

    // --- refusals and flashes -----------------------------------------------------------

    public static function assertForbidden(TestResponse $response, string $code = 'FORBIDDEN'): void
    {
        $response->assertStatus(403);
        expect(self::component($response))->toBe('Admin/Error')
            ->and(self::props($response)['status'] ?? null)->toBe(403)
            ->and(self::props($response)['code'] ?? null)->toBe($code);
    }

    public static function assertSelfRefused(TestResponse $response): void
    {
        self::assertForbidden($response, 'ADMIN_SELF_ACTION');
    }

    /**
     * A redirect back whose next page carries the error flash with the code.
     */
    public static function assertFlashError(TestResponse $response, string $code): void
    {
        $response->assertRedirect();
        $page = self::get(null, (string) $response->headers->get('Location'));
        $flash = self::props($page)['flash']['error'] ?? null;

        expect($flash)->toBeArray("Expected a flash error [{$code}]")
            ->and($flash['code'] ?? null)->toBe($code)
            ->and($flash['message'] ?? '')->toBeString()->not->toBe('');
    }

    public static function assertFlashSuccess(TestResponse $response): void
    {
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $page = self::get(null, (string) $response->headers->get('Location'));
        $props = self::props($page);

        expect($props['flash']['error'] ?? null)->toBeNull()
            ->and($props['flash']['success'] ?? null)->toBeString()->not->toBe('');
    }

    public static function assertRedirectsToSetup(TestResponse $response): void
    {
        $response->assertRedirect(self::SETUP_URL);
    }

    public static function assertRedirectsToLogin(TestResponse $response): void
    {
        $response->assertRedirect(self::LOGIN_URL);
    }

    // --- logs ---------------------------------------------------------------------------

    /**
     * @return Collection<int, AdminLog>
     */
    public static function logs(?string $action = null): Collection
    {
        $query = AdminLog::query()->orderBy('id');

        if ($action !== null) {
            $query->where('action', $action);
        }

        return $query->get();
    }

    /**
     * Exactly one admin_logs row exists besides sensitive views, and it says this.
     * before/after are checked as subsets: they hold at least these fields with these values.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function assertLogged(AdminUser $staff, string $action, Model $subject, ?array $before = null, ?array $after = null, ?int $amount = null, ?AdminUser $approvedBy = null): AdminLog
    {
        $rows = AdminLog::query()->where('action', '!=', 'sensitive_view')->get();
        expect($rows)->toHaveCount(1, 'Expected exactly one admin_logs row, got '.$rows->pluck('action.value')->implode(', '));
        /** @var AdminLog $log */
        $log = $rows->first();

        expect($log->action->value)->toBe($action)
            ->and($log->admin_user_id)->toBe($staff->id)
            ->and($log->role->value)->toBe($staff->role->value)
            ->and($log->subject_type)->toBe($subject->getMorphClass())
            ->and($log->subject_id)->toBe($subject->getKey())
            ->and($log->amount)->toBe($amount)
            ->and($log->approved_by)->toBe($approvedBy?->id)
            ->and($log->reason)->toBeString()->not->toBe('')
            ->and((string) DB::table('admin_logs')->where('id', $log->id)->value('ip'))->not->toBe('');

        if ($before !== null) {
            expect($log->before)->toBeArray()->toMatchArray($before);
        }

        if ($after !== null) {
            expect($log->after)->toBeArray()->toMatchArray($after);
        }

        return $log;
    }

    public static function assertNotLogged(): void
    {
        expect(AdminLog::query()->where('action', '!=', 'sensitive_view')->count())->toBe(0, 'Expected no admin_logs row');
    }

    public static function sensitiveViews(?Model $subject = null): int
    {
        $query = AdminLog::query()->where('action', 'sensitive_view');

        if ($subject !== null) {
            $query->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey());
        }

        return $query->count();
    }

    // --- nothing-written checks ---------------------------------------------------------

    /**
     * Every row an 8a admin action could change, for "nothing was written" assertions.
     *
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        $rows = fn (string $table, array $columns) => DB::table($table)->orderBy('id')->get($columns)->map(fn (object $r) => (array) $r)->all();

        return [
            'admin_logs' => DB::table('admin_logs')->where('action', '!=', 'sensitive_view')->count(),
            'ledger' => DB::table('ledger_entries')->count(),
            'wallets' => WalletFixtures::snapshot(),
            'notifications' => DB::table('notifications')->count(),
            'chat' => DB::table('chat_messages')->count(),
            'tasks' => $rows('tasks', ['id', 'status', 'moderation', 'version', 'cancel_reason', 'completed_by', 'deleted_at']),
            'disputes' => $rows('disputes', ['id', 'status', 'outcome', 'worker_share', 'admin_user_id', 'admin_note']),
            'reports' => $rows('reports', ['id', 'status', 'action_taken', 'reviewed_by']),
            'users' => $rows('users', ['id', 'status', 'tier', 'suspended_reason', 'legal_name']),
            'stats' => DB::table('user_stats')->orderBy('user_id')->get()->map(fn (object $r) => (array) $r)->all(),
            'verifications' => $rows('verifications', ['id', 'status', 'reject_reason', 'reviewed_by', 'revoked_at']),
            'applications' => $rows('applications', ['id', 'status']),
        ];
    }

    /**
     * state() plus every row of the named tables (8b: adjustment_requests, fraud_flags,
     * settings, moderation_words, categories, barangays, admin_users, ledger_entries).
     * Kept apart from state() so the 8a tests never depend on 8b tables.
     *
     * @return array<string, mixed>
     */
    public static function stateWith(string ...$tables): array
    {
        $state = self::state();

        foreach ($tables as $table) {
            $order = $table === 'settings' ? 'key' : 'id';
            $state["table:{$table}"] = DB::table($table)->orderBy($order)->get()->map(fn (object $r) => (array) $r)->all();
        }

        return $state;
    }

    /**
     * Give the platform wallet spendable points the only legal way: a user's paid
     * cash-in moved to the platform by an adjustment. The adjusting staff member is
     * an inactive moderator, so they never count as an eligible approver.
     */
    public static function fundPlatform(int $points): void
    {
        $donor = User::factory()->tier1()->create();
        WalletFixtures::fund($donor, $points);
        $seeder = AdminUser::factory()->create(['role' => AdminRole::Moderator, 'active' => false]);
        WalletFixtures::service()->adjust($donor, -$points, $seeder, 'Seed the platform wallet', 'seed-platform-'.$donor->id);
    }

    /**
     * Count of admin_logs rows other than sensitive views, optionally of one action.
     */
    public static function writes(?string $action = null): int
    {
        $query = DB::table('admin_logs')->where('action', '!=', 'sensitive_view');

        return ($action === null ? $query : $query->where('action', $action))->count();
    }

    /**
     * The next INSERT into admin_logs throws after it ran, inside the action's transaction:
     * the forced failure that must roll back both the change and the log.
     */
    public static function failAfterLog(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (preg_match('/^\s*insert\s+into\s+`?admin_logs`?/i', $query->sql) === 1) {
                throw new RuntimeException('Forced failure after the admin log write.');
            }
        });
    }
}
