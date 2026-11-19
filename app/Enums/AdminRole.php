<?php

namespace App\Enums;

enum AdminRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Moderator = 'moderator';

    public function can(AdminAbility $ability): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Admin => ! in_array($ability, [AdminAbility::SettingsEdit, AdminAbility::StaffManage, AdminAbility::OpsManage], true),
            self::Moderator => in_array($ability, [
                AdminAbility::Dashboard,
                AdminAbility::VerificationsReview,
                AdminAbility::DisputesView,
                AdminAbility::ReportsModerate,
                AdminAbility::UsersView,
                AdminAbility::UsersWarn,
                AdminAbility::UsersNote,
                AdminAbility::ModerationWordsEdit,
                AdminAbility::LogsView,
            ], true),
        };
    }

    /**
     * @return list<AdminAbility>
     */
    public function abilities(): array
    {
        return array_values(array_filter(AdminAbility::cases(), fn (AdminAbility $ability) => $this->can($ability)));
    }
}
