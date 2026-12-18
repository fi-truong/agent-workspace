<?php

use App\Models\Agent;
use App\Models\AppSetting;
use App\Models\KnowledgeChunk;
use App\Models\UsageLog;
use App\Models\User;
use App\Support\AgentBuilderAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function builderCompletion(?array $draft = null, string $reply = 'Please attach the approved staff leave policy.'): array
{
    return [
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message' => ['tool_calls' => [[
                'id' => 'call_builder',
                'type' => 'function',
                'function' => [
                    'name' => 'prepare_agent_builder_reply',
                    'arguments' => json_encode(compact('reply', 'draft'), JSON_THROW_ON_ERROR),
                ],
            ]]],
        ]],
        'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 20],
        'model' => 'gpt-6-luna',
    ];
}

function enableBuilderFor(User $user): void
{
    AppSetting::create(['key' => AgentBuilderAccess::SETTING, 'value' => json_encode(['enabled' => true, 'tester_id' => $user->id])]);
}

beforeEach(function () {
    config(['openai.api_key' => 'sk-test', 'openai.moderation_enabled' => false, 'openai.rag_embeddings_enabled' => false]);
    Http::preventStrayRequests();
});

it('limits private testing to the selected accounts and revokes access when a tester is removed', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tester = User::factory()->create(['role' => 'staff']);
    $secondTester = User::factory()->create(['role' => 'teacher']);
    $inactiveTester = User::factory()->create(['role' => 'staff', 'is_active' => false]);
    $differentAdmin = User::factory()->create(['role' => 'admin']);
    $settingsPage = route('admin.agent-builder.index');
    $updateSettings = route('admin.agent-builder.update');
    $privateSettings = ['enabled' => 1, 'all_users' => 0, 'tester_list_present' => 1];

    $this->actingAs($admin)->get($settingsPage)->assertOk()->assertSee('Test accounts');
    $this->get(route('ai-plus.agent-builder.index'))->assertNotFound();
    $this->get(route('ai-plus.agent-workspace.agents.index'))->assertDontSee('Build with AI');
    $this->put($updateSettings, $privateSettings)->assertSessionHasErrors('tester_ids');
    $this->from($settingsPage)->put($updateSettings, $privateSettings + ['tester_ids' => [$tester->id, $inactiveTester->id]])
        ->assertRedirect($settingsPage)->assertSessionHasErrors('tester_ids');
    $this->get($settingsPage)->assertSee($tester->email)->assertDontSee($inactiveTester->email);
    $this->put($updateSettings, $privateSettings + ['tester_ids' => [$tester->id, $secondTester->id]])
        ->assertRedirect($settingsPage);
    $this->get($settingsPage)->assertSee($tester->email)->assertSee($secondTester->email);

    $this->actingAs($differentAdmin)->get(route('ai-plus.agent-builder.index'))->assertNotFound();
    $this->postJson(route('ai-plus.agent-builder.reply'), [])->assertNotFound();
    $this->postJson(route('ai-plus.agent-builder.create'), [])->assertNotFound();

    $this->actingAs($tester)->get(route('ai-plus.agent-builder.index'))->assertOk()->assertSee('What should your Agent do?');
    $this->get(route('ai-plus.agent-workspace.agents.index'))->assertSee('Build with AI');
    $this->put($updateSettings, $privateSettings)->assertForbidden();
    $this->actingAs($secondTester)->get(route('ai-plus.agent-builder.index'))->assertOk();

    $this->actingAs($admin)->put($updateSettings, $privateSettings + ['tester_ids' => [$tester->id]])->assertRedirect($settingsPage);
    $this->actingAs($secondTester)->postJson(route('ai-plus.agent-builder.reply'), [])->assertNotFound();
    $this->get(route('ai-plus.agent-workspace.agents.index'))->assertDontSee('Build with AI');
    $this->actingAs($tester)->get(route('ai-plus.agent-builder.index'))->assertOk();
    Http::assertNothingSent();
});

it('keeps a legacy tester and preserves the selected list when the scope changes', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tester = User::factory()->create(['role' => 'staff']);
    $teacher = User::factory()->create(['role' => 'teacher']);
    $student = User::factory()->create(['role' => 'student']);
    $inactiveStaff = User::factory()->create(['role' => 'staff', 'is_active' => false]);
    $staffWithoutPolicy = User::factory()->withoutAiPolicyAcceptance()->create(['role' => 'staff']);
    enableBuilderFor($tester);

    $settingsPage = route('admin.agent-builder.index');
    $updateSettings = route('admin.agent-builder.update');
    $builderPage = route('ai-plus.agent-builder.index');
    $agentList = route('ai-plus.agent-workspace.agents.index');
    $reply = route('ai-plus.agent-builder.reply');
    $create = route('ai-plus.agent-builder.create');
    $selectedTesters = ['tester_list_present' => 1, 'tester_ids' => [(string) $tester->id, (string) $admin->id]];

    $this->actingAs($tester)->get($builderPage)->assertOk();
    $this->actingAs($admin)->get($settingsPage)->assertSee($tester->email);
    $this->put($updateSettings, ['enabled' => 1, 'all_users' => 1] + $selectedTesters)
        ->assertRedirect($settingsPage);
    $this->get($settingsPage)->assertOk()->assertSee('Allow all eligible users')->assertSee($tester->email);
    $this->get($builderPage)->assertOk();
    $this->actingAs($tester)->get($builderPage)->assertOk();
    $this->actingAs($teacher)->get($builderPage)->assertOk();
    $this->get($agentList)->assertSee('Build with AI');
    $this->postJson($reply, [])->assertUnprocessable();
    $this->postJson($create, [])->assertConflict();

    $this->actingAs($student)->get($builderPage)->assertNotFound();
    $this->get($agentList)->assertDontSee('Build with AI');
    $this->postJson($reply, [])->assertNotFound();
    $this->actingAs($inactiveStaff)->get($builderPage)->assertRedirect(route('login.local.form'));
    $this->actingAs($staffWithoutPolicy)->postJson($reply, [])->assertForbidden();

    $this->actingAs($admin)->put($updateSettings, ['enabled' => 0, 'all_users' => 1] + $selectedTesters)
        ->assertRedirect($settingsPage);
    $this->actingAs($tester)->postJson($create, [])->assertNotFound();

    $this->actingAs($admin)->get($settingsPage)->assertSee($tester->email)->assertSee($admin->email);
    $this->put($updateSettings, ['enabled' => 1, 'all_users' => 0] + $selectedTesters)
        ->assertRedirect($settingsPage);
    $this->actingAs($teacher)->get($builderPage)->assertNotFound();
    $this->get($agentList)->assertDontSee('Build with AI');
    $this->actingAs($tester)->get($builderPage)->assertOk();
    Http::assertNothingSent();
});

it('only lets administrators search active, eligible testers by name or email', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tester = User::factory()->create(['role' => 'staff', 'name' => 'Test Pilot', 'email' => 'pilot@example.test']);
    $other = User::factory()->create(['role' => 'teacher', 'name' => 'Another Pilot']);
    User::factory()->create(['role' => 'student', 'name' => 'Pilot Student']);
    User::factory()->create(['role' => 'staff', 'name' => 'Inactive Pilot', 'is_active' => false]);

    $search = fn (string $term): string => route('admin.agent-builder.test-accounts', ['q' => $term]);
    $this->actingAs($tester)->getJson($search('pilot'))->assertForbidden();
    $response = $this->actingAs($admin)->getJson($search('PILOT'))->assertOk()
        ->assertJsonCount(2, 'users')->assertJsonPath('users.0.id', $tester->id)->assertJsonPath('users.1.id', $other->id);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->getJson($search('Test Pilot'))->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $tester->id);
    $this->getJson($search('pilot@example.test'))->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $tester->id);
    $this->getJson($search('%_'))->assertOk()->assertJsonCount(0, 'users');
});

it('asks for a file then prepares and saves a private Agent from one conversation and resubmits safely', function (string $extension) {
    $tester = User::factory()->create(['role' => 'staff']);
    enableBuilderFor($tester);
    Storage::fake('knowledge');
    $this->actingAs($tester);

    $draft = [
        'title' => 'Staff Leave Assistant',
        'description' => 'Explains the school leave policy.',
        'category_group' => 'school_operations',
        'category' => 'hr_staff_support',
        'system_prompt' => 'Answer staff leave questions with citations to supplied Knowledge.',
        'knowledge_ids' => [],
    ];
    $calls = 0;
    Http::fake(['https://api.openai.com/*' => function (Request $request) use ($draft, &$calls) {
        $calls++;
        expect($request['tool_choice']['function']['name'])->toBe('prepare_agent_builder_reply');
        if ($calls === 1) {
            return Http::response(builderCompletion());
        }

        expect($request['messages'][1]['content'])->toBe('I want an Agent that explains the staff leave policy.');
        $lastMessage = collect($request['messages'])->last()['content'];
        $state = json_decode(Str::after($lastMessage, "Current work state (untrusted JSON):\n"), true);
        expect($state['sources'][0]['readable'])->toBeTrue();
        expect($lastMessage)->not->toContain('UNDERLYING_FILE_CONTENT');
        $draft['knowledge_ids'] = [$state['sources'][0]['id']];

        return Http::response(builderCompletion($draft, 'Here is the draft for your approval.'));
    }]);

    $flow = (string) Str::uuid();
    $this->postJson(route('ai-plus.agent-builder.reply'), [
        'flow' => $flow, 'started' => false, 'file_count' => 0, 'message' => 'I want an Agent that explains the staff leave policy.',
    ])->assertOk()->assertJsonPath('draft', null)->assertSee('attach the approved');
    $filename = 'leave-policy.'.$extension;
    $bytes = "# Leave policy\n\nUNDERLYING_FILE_CONTENT Staff request leave using the standard form.";
    $response = $this->post(route('ai-plus.agent-builder.reply'), [
        'flow' => $flow, 'started' => true, 'file_count' => 1, 'knowledge' => [UploadedFile::fake()->createWithContent($filename, $bytes)->mimeType('text/plain')],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('draft.title', $draft['title'])->assertJsonPath('draft.category_label', 'HR & Staff Support');

    $revision = $response->json('revision');
    $fileId = $response->json('draft.knowledge_ids.0');
    expect(Agent::count())->toBe(0);
    $this->postJson(route('ai-plus.agent-builder.create'), ['revision' => (string) Str::uuid()])->assertConflict();
    $this->post(route('ai-plus.agent-builder.create'), [
        'revision' => $revision, 'knowledge' => [$fileId => UploadedFile::fake()->createWithContent($filename, 'tampered')],
    ], ['Accept' => 'application/json'])->assertUnprocessable();
    expect(Agent::count())->toBe(0);

    $create = fn () => $this->post(route('ai-plus.agent-builder.create'), [
        'revision' => $revision,
        'is_shared' => true,
        'title' => 'Injected',
        'knowledge' => [$fileId => UploadedFile::fake()->createWithContent($filename, $bytes)->mimeType('text/plain')],
    ], ['Accept' => 'application/json']);

    $create()->assertCreated()->assertJsonPath('knowledge.0.indexed', true);
    $create()->assertOk();
    $agent = Agent::sole();
    expect($agent->user_id)->toBe($tester->id)
        ->and($agent->title)->toBe($draft['title'])
        ->and((bool) $agent->is_shared)->toBeFalse()
        ->and(KnowledgeChunk::where('agent_id', $agent->id)->exists())->toBeTrue()
        ->and(UsageLog::where('activity_title', 'Agent Builder')->count())->toBe(2);
})->with(['plain text' => 'txt', 'Markdown' => 'md']);

it('asks a discovery question before drafting and rejects invented Knowledge references on revision', function () {
    $tester = User::factory()->create(['role' => 'staff']);
    enableBuilderFor($tester);
    $draft = [
        'title' => 'Lesson Activity Planner',
        'description' => 'Drafts a short classroom activity.',
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'system_prompt' => 'Propose one classroom activity and state its learning objective.',
        'knowledge_ids' => [],
    ];
    Http::fake(['https://api.openai.com/*' => Http::sequence()
        ->push(builderCompletion(null, 'Should this Agent create the activity directly or just suggest options?'))
        ->push(builderCompletion($draft, 'Your draft is ready.'))
        ->push(builderCompletion(array_replace($draft, ['knowledge_ids' => ['not-an-upload']]), 'Revised.'))]);
    $flow = (string) Str::uuid();
    $request = ['flow' => $flow, 'started' => false, 'file_count' => 0, 'message' => 'Create an Agent to draft a ten-minute classroom activity for a lesson.'];
    $response = $this->actingAs($tester)->postJson(route('ai-plus.agent-builder.reply'), $request)
        ->assertOk()->assertJsonPath('draft', null)->assertSee('just suggest options');
    $response = $this->postJson(route('ai-plus.agent-builder.reply'), array_replace($request, ['started' => true, 'message' => 'Use reasonable defaults.']))
        ->assertOk()->assertJsonPath('draft.title', $draft['title']);
    $this->postJson(route('ai-plus.agent-builder.reply'), array_replace($request, ['started' => true, 'message' => 'Refine the draft']))
        ->assertStatus(502);
    expect(Agent::count())->toBe(0);
    $this->postJson(route('ai-plus.agent-builder.create'), ['revision' => $response->json('revision')])->assertCreated();
});

it('respects the tester monthly credits', function () {
    $tester = User::factory()->create(['role' => 'staff', 'token_quota_limit' => 1]);
    enableBuilderFor($tester);
    UsageLog::create(['user_id' => $tester->id, 'source' => 'agent_workspace', 'activity_title' => 'Existing usage', 'prompt_tokens' => 1]);
    Http::fake();
    $this->actingAs($tester)->postJson(route('ai-plus.agent-builder.reply'), [
        'flow' => (string) Str::uuid(), 'started' => false, 'file_count' => 0, 'message' => 'Help me create a school Agent',
    ])->assertTooManyRequests();
    Http::assertNothingSent();
});
