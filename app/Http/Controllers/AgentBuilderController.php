<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreBuiltAgentRequest;
use App\Models\KnowledgeChunk;
use App\Models\User;
use App\Services\AgentBuilderService;
use App\Services\KnowledgeService;
use App\Services\PiiFilterService;
use App\Services\TokenQuotaService;
use App\Services\WorkUsePolicyService;
use App\Support\AgentCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AgentBuilderController extends Controller
{
    public function index(): View
    {
        return view('ai-plus.agent-workspace.agent-builder', ['flow' => (string) Str::uuid()]);
    }

    public function reply(Request $request, AgentBuilderService $builder, KnowledgeService $knowledge, PiiFilterService $pii, WorkUsePolicyService $policy, TokenQuotaService $quota): JsonResponse
    {
        $data = $request->validate([
            'flow' => ['required', 'uuid'],
            'started' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:5000'],
            'file_count' => ['required', 'integer', 'min:0'],
            ...KnowledgeService::validationRules(),
        ]);
        /** @var User $user */
        $user = $request->user();
        $message = trim($data['message'] ?? '');
        $files = $request->file('knowledge', []);
        if (count($files) !== (int) $data['file_count']) {
            throw ValidationException::withMessages(['knowledge' => 'The server did not receive all selected files. Try sending the files in smaller groups.']);
        }
        if ($message === '' && $files === []) {
            throw ValidationException::withMessages(['message' => 'Describe what you want the Agent to do or attach a requested file.']);
        }
        if ($quota->isExhausted($user)) {
            return response()->json(['message' => 'You have used all your LSTS AI+ Credits for this period.'], 429);
        }
        if ($pii->scan($message)['flagged'] || $policy->assess($user, $message, 'agent_builder')['moderation_flagged']) {
            throw ValidationException::withMessages(['message' => 'Remove sensitive information or revise the request before sending it again.']);
        }

        $state = $request->session()->get('agent_builder');
        if (! is_array($state) || $state['owner'] !== $user->id || $state['flow'] !== $data['flow']) {
            abort_if($request->boolean('started'), 409, 'This Builder session has changed. Open Agent Builder again.');
            $state = ['owner' => $user->id, 'flow' => $data['flow'], 'history' => [], 'sources' => [], 'draft' => null, 'revision' => null, 'created' => null];
        }
        abort_if($state['created'] !== null, 409, 'This draft was already saved. Open Agent Builder again to start another.');

        $receipts = [];
        foreach ($files as $key => $file) {
            $name = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension());
            if (! in_array($extension, KnowledgeService::ALLOWED_EXTENSIONS, true)) {
                throw ValidationException::withMessages(['knowledge' => 'Choose a supported Knowledge file.']);
            }
            if (in_array($name, array_column($state['sources'], 'original_name'), true)) {
                throw ValidationException::withMessages(['knowledge' => 'Use a distinct filename for each Knowledge file.']);
            }

            try {
                $binary = $file->get();
                $text = $binary === false ? '' : $knowledge->previewKnowledgeText($binary, $extension);
            } catch (\Throwable) {
                $text = '';
            }
            $studentRisks = array_intersect(['student_id_batch', 'student_record_context'], array_keys($pii->scan($text)['matches']));
            if ($studentRisks !== []) {
                throw ValidationException::withMessages(['knowledge' => 'Remove sensitive student records before attaching the file.']);
            }
            $id = 'file-'.(count($state['sources']) + 1);
            $state['sources'][$id] = [
                'id' => $id,
                'name' => $pii->redact($name),
                'original_name' => $name,
                'hash' => hash_file('sha256', $file->getPathname()),
                'readable' => trim($text) !== '',
            ];
            $receipts[$key] = $id;
        }

        $sources = array_values(array_map(fn (array $source): array => [
            'id' => $source['id'],
            'name' => $source['name'],
            'readable' => $source['readable'],
        ], $state['sources']));
        $message = $message !== '' ? $message : '[The user sent attachments without a message.]';
        try {
            $result = $builder->reply($user, $state['history'], $message, $sources, $state['draft']);
        } catch (\RuntimeException) {
            return response()->json(['message' => 'Agent Builder could not prepare a reply. Try sending this message again.'], 502);
        }

        $state['history'][] = ['role' => 'user', 'content' => $message];
        $state['history'][] = ['role' => 'assistant', 'content' => $pii->redact($result['reply'])];
        $state['draft'] = $result['draft'] === null ? $state['draft'] : array_map(
            fn (mixed $value): mixed => is_string($value) ? $pii->redact($value) : $value,
            $result['draft'],
        );
        $state['revision'] = $result['draft'] === null ? null : (string) Str::uuid();
        $request->session()->put('agent_builder', $state);

        $draft = $state['revision'] === null ? null : $state['draft'];
        if ($draft !== null) {
            $draft['category_label'] = AgentCategories::CATEGORIES[$draft['category_group']][$draft['category']];
            $draft['group_label'] = AgentCategories::GROUPS[$draft['category_group']];
        }

        return response()->json([
            'reply' => $pii->redact($result['reply']),
            'revision' => $state['revision'],
            'draft' => $draft,
            'sources' => $sources,
            'receipts' => $receipts,
        ]);
    }

    public function create(StoreBuiltAgentRequest $request, AgentController $agents): JsonResponse
    {
        $state = $request->session()->get('agent_builder');
        if ($state['created'] !== null) {
            return response()->json($state['created']);
        }

        $response = $agents->store($request);
        abort_unless($response instanceof JsonResponse && $response->getStatusCode() === 201, 500);
        $agent = $response->getData(true);
        $indexedNames = KnowledgeChunk::query()->where('agent_id', $agent['id'])->distinct()->pluck('source_file')->all();
        $result = [
            'chat_url' => route('ai-plus.agent-workspace.index', ['agent_id' => $agent['id']]),
            'knowledge' => array_values(array_map(
                fn (array $source): array => [
                    'name' => $source['name'],
                    'indexed' => in_array($source['original_name'], $indexedNames, true),
                ],
                array_intersect_key($state['sources'], array_flip($state['draft']['knowledge_ids'])),
            )),
        ];
        $state['created'] = $result;
        $request->session()->put('agent_builder', $state);

        return response()->json($result, 201);
    }
}
