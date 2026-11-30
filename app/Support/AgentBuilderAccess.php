<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\User;

final class AgentBuilderAccess
{
    public const SETTING = 'ai_plus_agent_builder_preview';

    public const ELIGIBLE_ROLES = ['admin', 'staff', 'teacher'];

    /** @return array{enabled: bool, all_users: bool, tester_ids: list<int>} */
    public static function settings(): array
    {
        $value = json_decode(AppSetting::value(self::SETTING, '{}'), true);
        $testerIds = $value['tester_ids'] ?? [(int) ($value['tester_id'] ?? 0)];

        return [
            'enabled' => ($value['enabled'] ?? false) === true,
            'all_users' => ($value['all_users'] ?? false) === true,
            'tester_ids' => array_values(array_filter((array) $testerIds, fn (mixed $id): bool => is_int($id) && $id > 0)),
        ];
    }

    public static function allows(?User $user): bool
    {
        if (! $user?->is_active || ! in_array($user->role, self::ELIGIBLE_ROLES, true)) {
            return false;
        }

        $settings = self::settings();

        return $settings['enabled'] && ($settings['all_users'] || in_array((int) $user->getKey(), $settings['tester_ids'], true));
    }
}
