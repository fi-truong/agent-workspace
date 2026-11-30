<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\User;

final class AgentBuilderAccess
{
    public const SETTING = 'ai_plus_agent_builder_preview';

    /** @return array{enabled: bool, tester_id: int} */
    public static function settings(): array
    {
        $value = json_decode(AppSetting::value(self::SETTING, '{}'), true);

        return [
            'enabled' => ($value['enabled'] ?? false) === true,
            'tester_id' => (int) ($value['tester_id'] ?? 0),
        ];
    }

    public static function allows(?User $user): bool
    {
        if (! $user?->is_active || ! in_array($user->role, ['admin', 'staff', 'teacher'], true)) {
            return false;
        }

        $settings = self::settings();

        return $settings['enabled'] && $settings['tester_id'] === (int) $user->getKey();
    }
}
