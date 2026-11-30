<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\AgentBuilderAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AgentBuilderSettingsController extends Controller
{
    public function index(Request $request): View
    {
        $settings = AgentBuilderAccess::settings();
        $tester = User::query()->whereKey($settings['tester_id'])->first();

        return view('admin.agent-builder.index', [
            'enabled' => $settings['enabled'],
            'allUsers' => $settings['all_users'],
            'email' => $tester === null ? $request->user()->email : $tester->email,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        $allUsers = $request->boolean('all_users');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'all_users' => ['sometimes', 'boolean'],
            'tester_email' => [Rule::excludeIf($allUsers), Rule::requiredIf($enabled && ! $allUsers), 'nullable', 'email', 'max:255'],
        ]);
        $tester = filled($data['tester_email'] ?? null)
            ? User::query()->where('email', $data['tester_email'])->where('is_active', true)
                ->whereIn('role', AgentBuilderAccess::ELIGIBLE_ROLES)->first()
            : null;

        if ($enabled && ! $allUsers && $tester === null) {
            throw ValidationException::withMessages(['tester_email' => 'Select an active administrator, staff member or teacher by email.']);
        }

        $settings = [
            'enabled' => $enabled,
            'all_users' => $allUsers,
            'tester_id' => $tester === null ? AgentBuilderAccess::settings()['tester_id'] : $tester->id,
        ];
        $setting = AppSetting::updateOrCreate(['key' => AgentBuilderAccess::SETTING], [
            'value' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
        AdminAuditLog::record('agent_builder.preview_updated', $setting, $settings);

        $message = match (true) {
            ! $enabled => 'Agent Builder is off.',
            $allUsers => 'Agent Builder is available to all eligible users.',
            default => 'Private preview enabled.',
        };

        return to_route('admin.agent-builder.index')->with('success', $message);
    }
}
