<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Exceptions\Domain\AdminSelfAction;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\LastOwner;
use App\Mail\StaffAccountChanged;
use App\Models\AdminUser;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Staff accounts, owner only (decision 0008, Q4, Q23). An owner-set password
 * is temporary: it is returned once for the screen, stored only as a hash,
 * and password_changed_at stays null until the staff member replaces it.
 */
class StaffService
{
    public const TEMPORARY_PASSWORD_LENGTH = 16;

    public const MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    /**
     * @return array{0: AdminUser, 1: string} the new staff member and their temporary password
     */
    public function create(AdminUser $owner, string $name, string $email, AdminRole $role, ?User $linked, string $reason): array
    {
        $password = $this->temporaryPassword();

        $staff = $this->unique(fn () => DB::transaction(function () use ($owner, $name, $email, $role, $linked, $password, $reason): AdminUser {
            $this->gate->authorize($owner, AdminAbility::StaffManage);

            $staff = new AdminUser;
            $staff->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role' => $role,
                'linked_user_id' => $linked?->id,
                'active' => true,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'password_changed_at' => null,
            ])->save();
            $this->logger->write($owner, AdminAction::StaffCreate, $staff, $reason, [], [
                'name' => $name, 'email' => $email, 'role' => $role->value, 'linked_user' => $linked?->ulid,
            ]);
            $this->alert($owner, $staff, "New {$role->value} account");

            return $staff;
        }, 3));

        return [$staff, $password];
    }

    public function changeRole(AdminUser $owner, AdminUser $staff, AdminRole $role, string $reason): AdminUser
    {
        return DB::transaction(function () use ($owner, $staff, $role, $reason): AdminUser {
            [$actor, $target, $owners] = $this->lockForOwnerChange($owner, $staff);

            if ($actor->id === $target->id) {
                throw new AdminSelfAction;
            }

            if ($target->role === $role) {
                return $target;
            }

            if ($target->role === AdminRole::Owner && $target->active && $this->activeOwners($owners) <= 1) {
                throw new LastOwner;
            }

            $before = $target->role->value;
            $target->forceFill(['role' => $role])->save();
            $this->logger->write($actor, AdminAction::RoleChange, $target, $reason, ['role' => $before], ['role' => $role->value]);

            if ($role === AdminRole::Owner) {
                $this->alert($actor, $target, 'Role changed to owner');
            }

            return $target;
        }, 3);
    }

    /**
     * An owner may link their own unlinked row, never unlink or relink it:
     * that would lift the self-action guard off the account they hold.
     */
    public function link(AdminUser $owner, AdminUser $staff, ?User $user, string $reason): AdminUser
    {
        return $this->unique(fn () => DB::transaction(function () use ($owner, $staff, $user, $reason): AdminUser {
            [$actor, $target] = $this->lockStaff($owner, $staff);

            if ($target->id === $actor->id && $target->linked_user_id !== null) {
                throw new AdminSelfAction;
            }

            if ($target->linked_user_id === $user?->id) {
                return $target;
            }

            $previous = $target->linkedUser?->ulid;
            $target->forceFill(['linked_user_id' => $user?->id])->save();

            if ($user === null) {
                $this->logger->write($actor, AdminAction::StaffUnlink, $target, $reason, ['linked_user' => $previous]);
            } else {
                $this->logger->write($actor, AdminAction::StaffLink, $target, $reason, $previous === null ? [] : ['linked_user' => $previous], ['linked_user' => $user->ulid]);
            }

            if ($target->id !== $actor->id) {
                $this->alert($actor, $target, $user === null ? 'App account unlinked' : 'App account linked');
            }

            return $target;
        }, 3));
    }

    /**
     * Their sessions end on their next request (EnsureAdminActive), and the
     * session_version bump keeps them ended after a reactivation.
     */
    public function deactivate(AdminUser $owner, AdminUser $staff, string $reason): AdminUser
    {
        return DB::transaction(function () use ($owner, $staff, $reason): AdminUser {
            [$actor, $target, $owners] = $this->lockForOwnerChange($owner, $staff);

            if (! $target->active) {
                throw new InvalidTransition('inactive', 'This staff member is already inactive.');
            }

            if ($target->role === AdminRole::Owner && $this->activeOwners($owners) <= 1) {
                throw new LastOwner;
            }

            $target->forceFill(['active' => false, 'session_version' => $target->session_version + 1])->save();
            $this->logger->write($actor, AdminAction::StaffDeactivate, $target, $reason, ['active' => true], ['active' => false]);

            return $target;
        }, 3);
    }

    public function reactivate(AdminUser $owner, AdminUser $staff, string $reason): AdminUser
    {
        return DB::transaction(function () use ($owner, $staff, $reason): AdminUser {
            [$actor, $target] = $this->lockStaff($owner, $staff);

            if ($target->active) {
                throw new InvalidTransition('active', 'This staff member is already active.');
            }

            $target->forceFill(['active' => true])->save();
            $this->logger->write($actor, AdminAction::StaffReactivate, $target, $reason, ['active' => false], ['active' => true]);

            return $target;
        }, 3);
    }

    /**
     * Their sessions end (session_version); after signing in again they go to
     * the 2FA setup page (RequireTwoFactor). Allowed on an owner's own row so
     * they can re-enrol, which signs them out too.
     */
    public function resetTwoFactor(AdminUser $owner, AdminUser $staff, string $reason): AdminUser
    {
        return DB::transaction(function () use ($owner, $staff, $reason): AdminUser {
            [$actor, $target] = $this->lockStaff($owner, $staff);

            $target->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'session_version' => $target->session_version + 1,
            ])->save();
            $this->logger->write($actor, AdminAction::StaffTwoFactorReset, $target, $reason);
            $this->alert($actor, $target, 'Two-factor authentication reset');

            return $target;
        }, 3);
    }

    /**
     * Q4: no self-service reset; the owner sets a new temporary password for
     * someone else (their own goes through the change-password page).
     *
     * @return string the temporary password
     */
    public function resetPassword(AdminUser $owner, AdminUser $staff, string $reason): string
    {
        $password = $this->temporaryPassword();

        DB::transaction(function () use ($owner, $staff, $password, $reason): void {
            [$actor, $target] = $this->lockStaff($owner, $staff);

            if ($target->id === $actor->id) {
                throw new AdminSelfAction;
            }

            $target->forceFill(['password' => $password, 'password_changed_at' => null, 'session_version' => $target->session_version + 1])->save();
            $this->logger->write($actor, AdminAction::StaffPasswordReset, $target, $reason);
            $this->alert($actor, $target, 'Password reset');
        }, 3);

        return $password;
    }

    /**
     * Ends the staff member's other sessions; the caller keeps its own by
     * storing the returned session version.
     */
    public function changePassword(AdminUser $staff, string $password): int
    {
        return DB::transaction(function () use ($staff, $password): int {
            $row = AdminUser::query()->whereKey($staff->id)->lockForUpdate()->firstOrFail();
            $row->forceFill(['password' => $password, 'password_changed_at' => now(), 'session_version' => $row->session_version + 1])->save();
            $this->logger->write($row, AdminAction::StaffPasswordChange, $row, 'Changed their own password');

            return $row->session_version;
        }, 3);
    }

    /**
     * Every owner row is locked with the target, the acting owner's own row
     * included (unlike the console lock order), so two owners demoting or
     * deactivating each other can't both pass the last-owner check.
     *
     * @return array{0: AdminUser, 1: AdminUser, 2: Collection<int, AdminUser>}
     */
    private function lockForOwnerChange(AdminUser $owner, AdminUser $staff): array
    {
        return $this->lockStaff($owner, $staff, AdminUser::query()->where('role', AdminRole::Owner)->pluck('id')->all());
    }

    /**
     * Locks the actor and target rows (and any others named) by primary key
     * in id order, and re-reads the actor under the lock: an owner
     * deactivated or demoted a moment ago is refused. An owner id read
     * before the lock can only miss a newer owner, which makes the
     * last-owner count err towards refusing.
     *
     * @param  list<int>  $others
     * @return array{0: AdminUser, 1: AdminUser, 2: Collection<int, AdminUser>}
     */
    private function lockStaff(AdminUser $owner, AdminUser $staff, array $others = []): array
    {
        $rows = AdminUser::query()
            ->whereKey(array_values(array_unique([$owner->id, $staff->id, ...$others])))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $actor = $rows->get($owner->id) ?? throw (new ModelNotFoundException)->setModel(AdminUser::class, [$owner->id]);
        $this->gate->authorize($actor, AdminAbility::StaffManage);

        $target = $rows->get($staff->id) ?? throw (new ModelNotFoundException)->setModel(AdminUser::class, [$staff->id]);

        return [$actor, $target, $rows];
    }

    /**
     * Once the change commits: one queued mail to every active owner and to
     * the staff member changed, so an owner taking over an account is seen.
     */
    private function alert(AdminUser $actor, AdminUser $target, string $change): void
    {
        $at = now()->setTimezone((string) config('app.display_timezone'))->format('Y-m-d H:i');

        DB::afterCommit(function () use ($actor, $target, $change, $at): void {
            AdminUser::query()
                ->where('active', true)
                ->where('role', AdminRole::Owner)
                ->whereKeyNot($target->id)
                ->orderBy('id')
                ->get()
                ->push($target)
                ->each(fn (AdminUser $recipient) => Mail::to($recipient)->queue(new StaffAccountChanged($change, "{$target->name} <{$target->email}>", $actor->name, $at)));
        });
    }

    /**
     * @param  Collection<int, AdminUser>  $rows
     */
    private function activeOwners(Collection $rows): int
    {
        return $rows->filter(fn (AdminUser $row) => $row->role === AdminRole::Owner && $row->active)->count();
    }

    private function temporaryPassword(): string
    {
        return Str::password(self::TEMPORARY_PASSWORD_LENGTH, symbols: false);
    }

    /**
     * Two owners saving the same e-mail or app account at once: the unique
     * index refuses the second, shown as the same validation error.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function unique(Closure $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'linked_user_id')
                ? ValidationException::withMessages(['linked_user' => 'This app account is already linked to a staff member.'])
                : ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }
    }
}
