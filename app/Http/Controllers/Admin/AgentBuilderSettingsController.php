<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\AgentBuilderAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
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
        $testerIds = $settings['tester_ids'];
        if ($request->session()->hasOldInput('tester_list_present')) {
            $testerIds = array_filter((array) $request->old('tester_ids', []),
                fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)));
        }

        return view('admin.agent-builder.index', [
            'enabled' => $settings['enabled'],
            'allUsers' => $settings['all_users'],
            'testers' => $this->eligibleUsers()->whereKey($testerIds)->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function searchTesters(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $term = mb_strtolower($data['q']);
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        $users = $this->eligibleUsers()
            ->where(function (Builder $query) use ($escaped): void {
                $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            })
            ->orderByRaw("CASE WHEN LOWER(email) = ? OR LOWER(name) = ? THEN 0 WHEN LOWER(name) LIKE ? ESCAPE '!' OR LOWER(email) LIKE ? ESCAPE '!' THEN 1 ELSE 2 END", [$term, $term, $escaped.'%', $escaped.'%'])
            ->orderBy('name')->orderBy('id')->limit(10)
            ->get(['id', 'name', 'email']);

        return response()->json(['users' => $users])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        $allUsers = $request->boolean('all_users');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'all_users' => ['sometimes', 'boolean'],
            'tester_list_present' => ['required', 'accepted'],
            'tester_ids' => [Rule::requiredIf($enabled && ! $allUsers), 'array', 'list'],
            'tester_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], [
            'tester_ids.required' => 'Select at least one test account to enable private testing.',
        ]);
        $testerIds = array_map('intval', $data['tester_ids'] ?? []);

        if ($testerIds !== [] && $this->eligibleUsers()->whereKey($testerIds)->count() !== count($testerIds)) {
            throw ValidationException::withMessages(['tester_ids' => 'One or more test accounts are unavailable. Review the list and save again.']);
        }

        $settings = [
            'enabled' => $enabled,
            'all_users' => $allUsers,
            'tester_ids' => $testerIds,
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

    /** @return Builder<User> */
    private function eligibleUsers(): Builder
    {
        return User::query()->where('is_active', true)->whereIn('role', AgentBuilderAccess::ELIGIBLE_ROLES);
    }
}
