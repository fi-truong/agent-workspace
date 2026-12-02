<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AppSetting;
use App\Models\Conversation;
use App\Models\ShowcaseUse;
use App\Models\User;
use App\Services\AgentConnectionService;
use App\Services\AgentSharingService;
use App\Services\ChatModelService;
use App\Services\TokenQuotaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AgentWorkspaceController extends Controller
{
    public function index(Request $request, TokenQuotaService $tokenQuotaService, AgentConnectionService $agentConnections): View
    {
        $user = Auth::user();

        // Mock data cho guest (chưa login)
        $conversations = [];
        $myAgents = [];
        $workflows = [];
        $tokenQuota = null;
        $userName = 'Teacher / Staff';
        $userInitials = 'TS';

        // Tin nhắn initial nếu mở lại conversation cũ qua ?conversation_id=
        $initialMessages = [];
        $activeAgent = null;
        $activeChatModel = ChatModelService::defaultModel();
        $activeSpecialistModel = ChatModelService::defaultSpecialistModel();
        $activeConversationTitle = null;
        $activeConversationId = $request->query('conversation_id');
        $selectedAgentId = null;
        $selectedAgentName = null;
        $agentAccessMessage = null;

        if ($user) {
            $conversationModels = $user->conversations()
                ->where('type', Conversation::TYPE_CHAT)
                ->with(['agent:id,title,user_id,avatar_path,is_shared,sharing_access,sharing_scope,sharing_department', 'agent.sharedRecipients:users.id'])
                ->latest('updated_at')
                ->get();
            $conversations = $conversationModels->map(fn ($c) => [
                'id' => $c->id, 'title' => $c->title, 'type' => 'chat', 'agent_id' => $c->agent_id,
            ])->toArray();
            $quickConversations = $conversationModels->whereNull('agent_id')->map(fn ($c) => [
                'id' => $c->id, 'title' => $c->title,
            ])->values()->all();
            $agentConversations = $conversationModels->filter(fn ($c) => $c->agent_id !== null && $c->agent !== null)
                ->groupBy('agent_id')
                ->map(fn ($group) => $group->map(fn ($c) => ['id' => $c->id, 'title' => $c->title])->values()->all())
                ->all();

            $myAgents = $user->agents()->latest()->get()->map(fn ($a) => [
                'id' => $a->id, 'title' => $a->title, 'avatar_url' => $a->avatar_url, 'type' => 'agent', 'is_owned' => true,
            ])->keyBy('id');
            // A Use-only showcase Agent remains a shortcut in this user's
            // workspace after its first Use. It is still the owner's Agent:
            // no setup or Knowledge is copied into the recipient account.
            ShowcaseUse::query()
                ->where('user_id', $user->id)
                ->with('showcase.sourceAgent.sharedRecipients:users.id')
                ->latest('updated_at')
                ->get()
                ->each(function (ShowcaseUse $use) use ($myAgents, $user, $agentConnections): void {
                    $sharedAgent = $use->showcase?->sourceAgent;
                    if (! $sharedAgent || ! $agentConnections->canUse($user, $sharedAgent) || $myAgents->has($sharedAgent->id)) {
                        return;
                    }

                    $myAgents->put($sharedAgent->id, [
                        'id' => $sharedAgent->id,
                        'title' => $sharedAgent->title,
                        'avatar_url' => $sharedAgent->avatar_url,
                        'type' => 'agent',
                        'is_owned' => false,
                        'is_used_shared' => true,
                    ]);
                });
            // A Use-only shared Agent is not owned by this user, but its
            // conversations still belong in the same sidebar tree.
            foreach ($conversationModels->filter(fn ($c) => $c->agent !== null) as $conversation) {
                if (! $myAgents->has($conversation->agent_id)) {
                    $myAgents->put($conversation->agent_id, [
                        'id' => $conversation->agent->id,
                        'title' => $agentConnections->canUse($user, $conversation->agent) ? $conversation->agent->title : 'Unavailable Agent',
                        'avatar_url' => $agentConnections->canUse($user, $conversation->agent) ? $conversation->agent->avatar_url : null,
                        'type' => 'agent',
                        'is_owned' => false,
                        'is_used_shared' => false,
                    ]);
                }
            }
            $myAgents = $myAgents->values()->all();

            $workflows = $user->workflows()->latest()->get()->map(fn ($w) => [
                'id' => $w->id, 'title' => $w->title, 'type' => 'workflow',
            ])->toArray();

            $tokenQuota = $tokenQuotaService->summary($user);
            $recentArtifacts = $user->aiArtifacts()->latest()->limit(10)->get(['id', 'name', 'mime_type', 'created_at']);
            $recentEmailDrafts = $user->emailDrafts()->latest()->limit(10)->get(['id', 'subject', 'created_at']);
            $userName = $user->name;
            $userInitials = $user->initials;

            if ($request->filled('agent_id')) {
                $requestedAgent = Agent::find($request->integer('agent_id'), ['id', 'user_id', 'title', 'avatar_path', 'is_shared', 'sharing_access', 'sharing_scope', 'sharing_department']);
                if ($requestedAgent && $agentConnections->canUse($user, $requestedAgent)) {
                    $selectedAgentId = $requestedAgent->id;
                    $selectedAgentName = $requestedAgent->title;
                } elseif ($requestedAgent && app(AgentSharingService::class)->canView($user, $requestedAgent)) {
                    $agentAccessMessage = 'You do not own this agent. Find it in Sharing & Showcase and use Copy and edit to add it to your workspace.';
                } else {
                    $agentAccessMessage = 'This agent is no longer available.';
                }
            }

            // Load history khi mở lại conversation cũ
            if ($activeConversationId) {
                $conversation = $user->conversations()->where('type', Conversation::TYPE_CHAT)->find($activeConversationId);

                if ($conversation) {
                    $activeChatModel = ChatModelService::resolve($conversation->chat_model);
                    $activeSpecialistModel = ChatModelService::resolveSpecialist($conversation->specialist_model);
                    $latestUserMessageId = $conversation->messages()
                        ->where('role', 'user')
                        ->max('id');
                    $initialMessages = $conversation->messages()
                        ->orderBy('id')
                        ->get()
                        ->map(fn ($m) => [
                            'id' => $m->id,
                            'role' => $m->role,
                            'content' => $this->displayMessageContent($m->role, $m->content),
                            'editable' => $m->role === 'user'
                                && $m->id === $latestUserMessageId
                                && $m->internal_context === null
                                && ! str_contains($m->content, '![Ảnh đính kèm]('),
                        ])
                        ->toArray();

                    // Files created before download links were stored in the
                    // assistant reply still exist in private artifact storage.
                    // Surface their links again when this conversation opens.
                    $history = implode("\n", array_column($initialMessages, 'content'));
                    $missingArtifactLinks = $user->aiArtifacts()
                        ->where('conversation_id', $conversation->id)
                        ->oldest()
                        ->get(['id', 'name'])
                        ->filter(fn ($artifact) => ! str_contains($history, '/ai-plus/artifacts/'.$artifact->id.'/download'))
                        ->map(fn ($artifact) => '📄 **File ready:** ['.$artifact->name.']('.route('ai-plus.artifacts.download', $artifact, false).')')
                        ->implode("\n");

                    if ($missingArtifactLinks !== '') {
                        $initialMessages[] = [
                            'role' => 'assistant',
                            'content' => "**Files created in this conversation**\n\n".$missingArtifactLinks,
                        ];
                    }

                    // Agent + tên prompt (conversation) gắn → hiển thị trong chat.
                    $activeAgent = $conversation->agent;
                    if ($activeAgent && ! $agentConnections->canUse($user, $activeAgent)) {
                        $activeAgent = null;
                        $agentAccessMessage = 'This shared agent is no longer available. Your conversation history is kept.';
                    }
                    $activeConversationTitle = $conversation->title;
                }
            }
        }

        $agentConnectionSummaries = [];
        if ($user && $agentConnections->enabled()) {
            // Include sidebar Agents for selections restored from browser storage,
            // as well as shared Agents opened directly or through an existing chat.
            $agentIds = array_column($myAgents, 'id');
            if ($selectedAgentId !== null) {
                $agentIds[] = $selectedAgentId;
            }
            if ($activeAgent !== null) {
                $agentIds[] = $activeAgent->id;
            }
            $parents = Agent::query()->whereIn('id', $agentIds)
                ->with(['connectedAgents:agents.id,agents.title,agents.user_id,agents.is_shared,agents.sharing_access,agents.sharing_scope,agents.sharing_department', 'sharedRecipients:users.id', 'connectedAgents.sharedRecipients:users.id'])
                ->get(['id', 'user_id', 'is_shared', 'sharing_access', 'sharing_scope', 'sharing_department']);
            foreach ($parents as $parent) {
                if (! $agentConnections->canUse($user, $parent)) {
                    continue;
                }

                $agentConnectionSummaries[$parent->id] = $parent->connectedAgents
                    ->filter(fn (Agent $child): bool => $child->id !== $parent->id && $agentConnections->canUse($user, $child))
                    ->take((int) config('agent_connections.max_connections', 10))
                    ->map(fn (Agent $child): array => ['id' => $child->id, 'title' => $child->title])
                    ->values()->all();
            }
        }

        $quickActions = [
            ['icon' => '🤖', 'label' => 'Create Agent', 'desc' => 'Build a custom AI assistant'],
        ];

        return view('ai-plus.agent-workspace.index', [
            'conversations' => $conversations,
            'quickConversations' => $quickConversations ?? [],
            'agentConversations' => $agentConversations ?? [],
            'myAgents' => $myAgents,
            'workflows' => $workflows,
            'quickActions' => $quickActions,
            'viewingAs' => 'Teacher / Staff',
            'userName' => $userName,
            'userInitials' => $userInitials,
            'activeAgent' => $activeAgent,
            'chatModels' => ChatModelService::options(),
            'activeChatModel' => $activeChatModel,
            'activeSpecialistModel' => $activeSpecialistModel,
            'agentConnectionSummaries' => $agentConnectionSummaries,
            'activeConversationTitle' => $activeConversationTitle,
            'tokenQuota' => $tokenQuota,
            'initialMessages' => $initialMessages,
            'activeConversationId' => $activeConversationId,
            'selectedAgentId' => $selectedAgentId,
            'selectedAgentName' => $selectedAgentName,
            'agentAccessMessage' => $agentAccessMessage,
            'recentArtifacts' => $recentArtifacts ?? collect(),
            'recentEmailDrafts' => $recentEmailDrafts ?? collect(),
            'imageGenerationEnabled' => AppSetting::boolean('ai_plus_image_generation_enabled'),
        ]);
    }

    public function searchConversations(Request $request, AgentSharingService $agentSharing): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $searchTerm = trim($validated['q']);
        if (mb_strlen($searchTerm) < 2) {
            return response()->json(['results' => [], 'has_more' => false]);
        }
        $page = (int) ($validated['page'] ?? 1);

        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $escapedSearchTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchTerm);
        $likeTerm = '%'.$escapedSearchTerm.'%';
        $matchingAgents = Agent::query()
            ->select('agents.id')
            ->whereRaw("title LIKE ? ESCAPE '!'", [$likeTerm])
            ->where(fn (Builder $agent) => $agent->where('agents.user_id', $user->id)
                ->orWhere('sharing_access', '!=', 'copy'));
        $agentSharing->constrain($matchingAgents, $user);

        $matches = $user->conversations()
            ->where('type', Conversation::TYPE_CHAT)
            ->where(function (Builder $query) use ($likeTerm, $matchingAgents): void {
                $query->whereRaw("title LIKE ? ESCAPE '!'", [$likeTerm])
                    ->orWhereIn('agent_id', $matchingAgents)
                    ->orWhereHas('messages', fn (Builder $messages) => $messages
                        ->whereIn('role', ['user', 'assistant'])
                        ->whereRaw("content LIKE ? ESCAPE '!'", [$likeTerm]));
            })
            ->with([
                'agent:id,title,user_id,is_shared,sharing_access,sharing_scope,sharing_department',
                'agent.sharedRecipients:users.id',
                'messages' => fn (HasMany $messages) => $messages
                    ->whereIn('role', ['user', 'assistant'])
                    ->whereRaw("content LIKE ? ESCAPE '!'", [$likeTerm])
                    ->latest('id')
                    ->limit(1),
            ])
            ->latest('updated_at')
            ->offset(($page - 1) * 20)
            ->limit(21)
            ->get(['id', 'agent_id', 'title', 'updated_at']);

        $hasMore = $matches->count() > 20;
        $results = $matches->take(20)->map(function (Conversation $conversation) use ($user, $agentSharing, $searchTerm): array {
            $agent = $conversation->agent;
            $context = 'Quick Chat';
            if ($conversation->agent_id !== null) {
                $context = $agent && $agentSharing->canUse($user, $agent)
                    ? $agent->title
                    : 'Agent chat';
            }

            $matchingMessage = $conversation->messages->first();

            return [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'context' => $context,
                'excerpt' => $matchingMessage ? $this->searchExcerpt($matchingMessage->content, $searchTerm) : null,
                'updated_at' => $conversation->updated_at?->toIso8601String(),
                'url' => route('ai-plus.agent-workspace.index', ['conversation_id' => $conversation->id]),
            ];
        })->values();

        return response()->json(['results' => $results, 'has_more' => $hasMore]);
    }

    private function searchExcerpt(string $content, string $searchTerm): string
    {
        $plainText = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        $position = mb_stripos($plainText, $searchTerm);
        $start = max(0, ($position === false ? 0 : $position) - 55);
        $excerpt = mb_substr($plainText, $start, 180);
        $prefix = $start > 0 ? '…' : '';
        $suffix = $start + mb_strlen($excerpt) < mb_strlen($plainText) ? '…' : '';

        return $prefix.$excerpt.$suffix;
    }

    private function secureAttachmentUrls(string $content): string
    {
        return preg_replace_callback(
            '#/storage/chat-attachments/(\d+)/([A-Za-z0-9_.-]+)#',
            fn (array $matches): string => route('ai-plus.agent-workspace.attachments.show', [
                'conversation' => $matches[1],
                'filename' => $matches[2],
            ], false),
            $content,
        ) ?? $content;
    }

    /** Correct historic model refusals when a real artifact was created anyway. */
    private function displayMessageContent(string $role, string $content): string
    {
        $content = $this->secureAttachmentUrls($content);
        if ($role === 'user') {
            // Older turns stored extracted document text in `content`. Keep the
            // attachment name visible but never render that internal reference
            // material as if the user had typed it.
            $content = preg_replace_callback(
                '/(?:\n\n)?📎 Tài liệu đính kèm(?: đã nhận)?: ([^\n]+).*?(?=(?:\n\n📎 Tài liệu đính kèm)|\z)/su',
                fn (array $matches): string => "\n\n📎 Tệp đính kèm: ".trim($matches[1]),
                $content,
            ) ?? $content;
        }
        if ($role !== 'assistant' || ! str_contains($content, '/ai-plus/artifacts/')) {
            return $content;
        }

        $normalized = mb_strtolower($content);
        $incorrectRefusal = str_contains($normalized, 'không có công cụ')
            || str_contains($normalized, 'không thể tạo')
            || str_contains($normalized, 'không thể cung cấp')
            || str_contains($normalized, 'cannot create')
            || str_contains($normalized, 'do not have the tools');
        if (! $incorrectRefusal) {
            return $content;
        }

        preg_match_all('/📄 \*\*File ready:\*\* \[[^\]]+\]\([^\)]+\)/u', $content, $matches);

        return $matches[0] === []
            ? $content
            : 'Đã tạo file từ nội dung liên quan trong cuộc chat này.'."\n\n".implode("\n", $matches[0]);
    }
}
