<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\AgentBuilderAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'email' => $tester === null ? $request->user()->email : $tester->email,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'tester_email' => ['required_if:enabled,1', 'nullable', 'email', 'max:255'],
        ]);
        $enabled = $request->boolean('enabled');
        $tester = filled($data['tester_email'] ?? null)
            ? User::query()->where('email', $data['tester_email'])->where('is_active', true)
                ->whereIn('role', ['admin', 'staff', 'teacher'])->first()
            : null;

        if ($enabled && $tester === null) {
            throw ValidationException::withMessages(['tester_email' => 'Select an active administrator, staff member or teacher by email.']);
        }

        $setting = AppSetting::updateOrCreate(['key' => AgentBuilderAccess::SETTING], [
            'value' => json_encode([
                'enabled' => $enabled,
                'tester_id' => $tester === null ? AgentBuilderAccess::settings()['tester_id'] : $tester->id,
            ], JSON_THROW_ON_ERROR),
        ]);
        AdminAuditLog::record('agent_builder.preview_updated', $setting, ['enabled' => $enabled, 'tester_id' => $tester?->id]);

        return to_route('admin.agent-builder.index')->with('success', $enabled ? 'Private preview enabled.' : 'Agent Builder is off.');
    }
}
