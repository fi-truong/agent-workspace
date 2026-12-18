<?php

use App\Models\Agent;
use App\Models\User;
use App\Services\KnowledgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

uses(RefreshDatabase::class)->group('agent', 'feature');

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    Storage::fake('knowledge');
    Storage::fake('agent-avatars');
});

it('stores uploaded txt file into knowledge path', function () {
    $file = UploadedFile::fake()->create('tai-lieu.txt', 10, 'text/plain');

    $response = $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Agent test',
        'system_prompt' => 'Bạn là trợ lý.',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(201);

    $agent = $this->user->agents()->first();
    expect($agent)->not->toBeNull();

    $knowledge = json_decode($agent->knowledge, true);
    expect($knowledge)->toBeArray()
        ->and($knowledge)->toHaveCount(1)
        ->and($knowledge[0]['original_name'])->toBe('tai-lieu.txt');

    Storage::disk('knowledge')->assertExists($knowledge[0]['path']);
});

it('stores a pdf file with correct mime', function () {
    $file = UploadedFile::fake()->create('tai-lieu.pdf', 20, 'application/pdf');

    $response = $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Agent pdf',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(201);
    Storage::disk('knowledge')->assertExists(Agent::first()->knowledge_files[0]['path']);
});

it('accepts a JPG image as Agent Knowledge for OCR indexing', function () {
    $file = UploadedFile::fake()->image('campus-notice.jpg', 1200, 800);

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Image Knowledge Agent',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    $knowledge = Agent::first()->knowledge_files;
    expect($knowledge)->toHaveCount(1)
        ->and($knowledge[0]['original_name'])->toBe('campus-notice.jpg');
    Storage::disk('knowledge')->assertExists($knowledge[0]['path']);
});

it('accepts an HTML file as Agent Knowledge', function () {
    $file = UploadedFile::fake()->createWithContent('saved-page.html', '<h1>School guide</h1><script>alert(1)</script><p>Useful content.</p>');

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Agent HTML',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    expect(Agent::first()->knowledge_files[0]['original_name'])->toBe('saved-page.html');
});

it('indexes and retrieves Markdown Knowledge when creating and updating an Agent', function () {
    config(['openai.rag_embeddings_enabled' => false]);
    $document = "# Quy trình triển lãm\n\n- Nhận tài liệu tại phòng Sao Mai.";
    $payload = ['category_group' => 'teaching', 'category' => 'lesson_planning', 'title' => 'Markdown Knowledge Agent'];
    $agentsUrl = '/ai-plus/agent-workspace/agents';
    $headers = ['Accept' => 'application/json'];

    $this->post($agentsUrl, $payload + [
        'knowledge' => [UploadedFile::fake()->createWithContent('trien-lam.md', $document)->mimeType('text/plain')],
    ], $headers)->assertCreated();

    $agent = Agent::sole();
    $path = $agent->knowledge_files[0]['path'];
    expect($path)->toEndWith('.md');
    Storage::disk('knowledge')->assertExists($path);
    $knowledge = app(KnowledgeService::class);
    $context = $knowledge->retrieveContextResult($agent, 'triển lãm');
    expect($context['context'])->toContain('trien-lam.md', $document);

    $revised = "# Quy trình triển lãm\n\n- Nhận tài liệu tại phòng Sao Hôm.";
    $this->put($agentsUrl.'/'.$agent->id, $payload + [
        'knowledge_remove' => [$path],
        'knowledge' => [UploadedFile::fake()->createWithContent('trien-lam-moi.md', $revised)->mimeType('text/markdown')],
    ], $headers)->assertOk();

    Storage::disk('knowledge')->assertMissing($path);
    $context = $knowledge->retrieveContextResult($agent->refresh(), 'triển lãm');
    expect($context['context'])->toContain('trien-lam-moi.md', $revised)->not->toContain('Sao Mai');
});

it('rejects uploads that are not UTF-8 text even if named Markdown', function (string $content, string $mime) {
    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Invalid Markdown Agent',
        'knowledge' => [UploadedFile::fake()->createWithContent('invalid.md', $content)->mimeType($mime)],
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('knowledge.0');
})->with([
    'PDF renamed as Markdown' => ['%PDF-1.7', 'application/pdf'],
    'invalid UTF-8' => ["# Caf\xE9", 'text/plain'],
]);

it('accepts a valid DOCX Knowledge file when PHP identifies its MIME as ZIP', function () {
    $path = tempnam(sys_get_temp_dir(), 'ai-plus-docx-');
    $word = new PhpWord;
    $word->addSection()->addText('Sample Knowledge document');
    IOFactory::createWriter($word, 'Word2007')->save($path);

    $contents = file_get_contents($path);
    unlink($path);
    expect($contents)->not->toBeFalse();

    $file = UploadedFile::fake()->createWithContent('school-guide.docx', $contents)->mimeType('application/zip');
    expect($file->guessExtension())->toBe('zip');

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'DOCX Knowledge Agent',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    expect(Agent::firstOrFail()->knowledge_files[0]['original_name'])->toBe('school-guide.docx');
});

it('rejects a DOCX extension when the ZIP does not contain a DOCX package', function () {
    $path = tempnam(sys_get_temp_dir(), 'ai-plus-invalid-docx-');
    $archive = new ZipArchive;
    expect($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $archive->addFromString('readme.txt', 'Not a Word document');
    $archive->close();

    $contents = file_get_contents($path);
    unlink($path);
    expect($contents)->not->toBeFalse();

    $file = UploadedFile::fake()->createWithContent('not-a-document.docx', $contents)->mimeType('application/zip');

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Invalid DOCX Agent',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertStatus(422);

    expect($this->user->agents()->count())->toBe(0);
});

it('does not render application-defined Agent Knowledge file limits', function () {
    $this->get('/ai-plus/agent-workspace/agents')
        ->assertOk()
        ->assertSee('Instructions (System Prompt)')
        ->assertSee('The server may enforce its own upload limits.')
        ->assertDontSee('maxKnowledgeFiles')
        ->assertDontSee('Up to 10 files per Agent');
});

it('shows every supported Knowledge extension in the file picker', function () {
    $this->get('/ai-plus/agent-workspace/agents')
        ->assertOk()
        ->assertSee('accept=".txt,.csv,.md,.html,.pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.png,.jpg,.jpeg,.gif,.webp"', false);
});

it('accepts Agent Knowledge files larger than the previous client-side five MB limit', function () {
    $file = UploadedFile::fake()->create('large-reference.txt', 6000, 'text/plain');

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Large Knowledge Agent',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    expect(Agent::firstOrFail()->knowledge_files)->toHaveCount(1);
});

it('stores a normalized private avatar for an Agent and allows the owner to view it', function () {
    $avatar = UploadedFile::fake()->image('agent-avatar.png', 640, 400);

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Avatar Agent',
        'avatar' => $avatar,
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    $agent = Agent::firstOrFail();
    expect($agent->avatar_path)->not->toBeNull()
        ->and($agent->avatar_url)->toContain('/avatar');
    Storage::disk('agent-avatars')->assertExists($agent->avatar_path);

    $this->get($agent->avatar_url)->assertOk();
});

it('lets an owner restore the default Agent icon by removing a custom avatar', function () {
    $agent = $this->user->agents()->create(['title' => 'Avatar Agent']);
    Storage::disk('agent-avatars')->put('avatars/agent.webp', 'image bytes');
    $agent->update(['avatar_path' => 'avatars/agent.webp']);

    $this->put('/ai-plus/agent-workspace/agents/'.$agent->id, [
        'title' => 'Avatar Agent',
        'remove_avatar' => '1',
    ], ['Accept' => 'application/json'])
        ->assertOk();

    expect($agent->fresh()->avatar_path)->toBeNull();
    Storage::disk('agent-avatars')->assertMissing('avatars/agent.webp');
});

it('rejects disallowed file extension', function () {
    $file = UploadedFile::fake()->create('malware.exe', 10, 'application/x-msdownload');

    $response = $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Agent test',
        'knowledge' => [$file],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(422);

    expect($this->user->agents()->count())->toBe(0);
    Storage::disk('knowledge')->assertDirectoryEmpty($this->user->id);
});

it('accepts more than ten Knowledge files for one Agent', function () {
    $files = collect(range(1, 11))
        ->map(fn (int $number) => UploadedFile::fake()->create("knowledge-{$number}.txt", 10, 'text/plain'))
        ->all();

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Many files',
        'knowledge' => $files,
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    expect($this->user->agents()->firstOrFail()->knowledge_files)->toHaveCount(11);
});

it('accepts Agent Knowledge with a combined size above fifty MB', function () {
    $files = collect(range(1, 4))
        ->map(fn (int $number) => UploadedFile::fake()->create("large-{$number}.txt", 14000, 'text/plain'))
        ->all();

    $this->post('/ai-plus/agent-workspace/agents', [
        'category_group' => 'teaching',
        'category' => 'lesson_planning',
        'title' => 'Large Knowledge set',
        'knowledge' => $files,
    ], ['Accept' => 'application/json'])
        ->assertStatus(201);

    expect($this->user->agents()->firstOrFail()->knowledge_files)->toHaveCount(4);
});

it('allows an Agent to retain existing Knowledge files and add more than ten in total', function () {
    $agent = $this->user->agents()->create([
        'title' => 'Agent with existing Knowledge',
    ]);
    $existingKnowledge = collect(range(1, 8))
        ->map(fn (int $number) => [
            'path' => "{$this->user->id}/{$agent->id}/existing-{$number}.txt",
            'original_name' => "existing-{$number}.txt",
        ])
        ->all();
    $agent->update(['knowledge' => json_encode($existingKnowledge)]);

    $newFiles = collect(range(1, 3))
        ->map(fn (int $number) => UploadedFile::fake()->create("new-{$number}.txt", 10, 'text/plain'))
        ->all();

    $this->put("/ai-plus/agent-workspace/agents/{$agent->id}", [
        'title' => 'Updated with more files',
        'knowledge' => $newFiles,
    ], ['Accept' => 'application/json'])
        ->assertOk();

    $agent->refresh();
    expect($agent->title)->toBe('Updated with more files')
        ->and($agent->knowledge_files)->toHaveCount(11);
});

it('keeps existing files and adds new files on update', function () {
    $oldFile = UploadedFile::fake()->create('cu.txt', 10, 'text/plain');
    $agent = $this->user->agents()->create([
        'title' => 'Agent test',
    ]);
    $knowledge = [['path' => '1/'.$agent->id.'/cu.txt', 'original_name' => 'cu.txt']];
    Storage::disk('knowledge')->put('1/'.$agent->id.'/cu.txt', 'nội dung cũ');
    $agent->update(['knowledge' => json_encode($knowledge)]);

    $newFile = UploadedFile::fake()->create('moi.txt', 10, 'text/plain');

    $response = $this->put("/ai-plus/agent-workspace/agents/{$agent->id}", [
        'title' => 'Agent test updated',
        'knowledge' => [$newFile],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(200);

    $agent->refresh();
    $saved = json_decode($agent->knowledge, true);
    expect($saved)->toHaveCount(2);

    Storage::disk('knowledge')->assertExists('1/'.$agent->id.'/cu.txt');
    $savedNew = collect($saved)->firstWhere('original_name', 'moi.txt');
    expect($savedNew)->not->toBeNull();
    Storage::disk('knowledge')->assertExists($savedNew['path']);
});

it('updates an Agent from multipart form data using method spoofing', function () {
    $agent = $this->user->agents()->create(['title' => 'Agent before edit']);
    $newFile = UploadedFile::fake()->create('updated-knowledge.txt', 10, 'text/plain');

    $this->post("/ai-plus/agent-workspace/agents/{$agent->id}", [
        '_method' => 'PUT',
        'title' => 'Agent after edit',
        'knowledge' => [$newFile],
    ], ['Accept' => 'application/json'])
        ->assertOk();

    $agent->refresh();
    expect($agent->title)->toBe('Agent after edit')
        ->and($agent->knowledge_files)->toHaveCount(1);
});

it('removes file when knowledge_remove sent', function () {
    $agent = $this->user->agents()->create(['title' => 'Agent test']);
    Storage::disk('knowledge')->put('1/'.$agent->id.'/xoa.txt', 'nội dung');
    $agent->update(['knowledge' => json_encode([
        ['path' => '1/'.$agent->id.'/xoa.txt', 'original_name' => 'xoa.txt'],
    ])]);

    $response = $this->put("/ai-plus/agent-workspace/agents/{$agent->id}", [
        'title' => 'Agent test',
        'knowledge_remove' => ['1/'.$agent->id.'/xoa.txt'],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(200);

    $agent->refresh();
    expect(json_decode($agent->knowledge, true))->toBeEmpty();
    Storage::disk('knowledge')->assertMissing('1/'.$agent->id.'/xoa.txt');
});

it('deletes agent knowledge directory on destroy', function () {
    $agent = $this->user->agents()->create(['title' => 'Agent test']);
    Storage::disk('knowledge')->put('1/'.$agent->id.'/file.txt', 'nội dung');

    $this->delete("/ai-plus/agent-workspace/agents/{$agent->id}", [], ['Accept' => 'application/json'])->assertStatus(200);

    Storage::disk('knowledge')->assertMissing('1/'.$agent->id.'/file.txt');
});
