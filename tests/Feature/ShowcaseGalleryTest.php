<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

test('the gallery link appears below the showcase introduction when the file is available', function () {
    $disk = Storage::fake('local');
    $this->actingAs(User::factory()->create());
    $index = route('ai-plus.sharing-showcase.index');
    $gallery = route('ai-plus.sharing-showcase.gallery');
    $file = 'showcase/agent-showcase-2026-12-16.html';

    $this->get($index)->assertOk()->assertDontSee($gallery, false);
    $this->get($gallery)->assertNotFound();

    $disk->put($file, '<html><title>Sample Gallery</title></html>');
    $this->get($index)
        ->assertOk()
        ->assertSeeInOrder(['Browse agents and AI projects', $gallery, 'Explore the AI+ Agent Showcase (16 December)', 'agents shared'], false);

    $response = $this->get($gallery)
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8');

    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($response->baseResponse->getFile()->getPathname())->toBe($disk->path($file))
        ->and($response->headers->get('Content-Security-Policy'))->toStartWith('sandbox allow-scripts;');
});

test('the gallery follows the showcase sign-in and AI policy requirements', function () {
    Storage::fake('local')->put('showcase/agent-showcase-2026-12-16.html', '<html></html>');
    $gallery = route('ai-plus.sharing-showcase.gallery');

    $this->get($gallery)->assertRedirect(route('login.local.form'));
    $this->actingAs(User::factory()->withoutAiPolicyAcceptance()->create())
        ->get($gallery)
        ->assertRedirect(route('ai-plus.policy-acceptance.show'));
});

test('the private event brochure is served with voting enabled when installed', function () {
    $file = 'showcase/agent-showcase-2026-12-16.html';
    $brochurePath = storage_path('app/private/'.$file);
    if (is_file($brochurePath) === false) {
        $this->markTestSkipped('The private brochure is installed separately from the repository.');
    }

    Storage::fake('local')->put($file, file_get_contents($brochurePath));
    $response = $this->actingAs(User::factory()->create())
        ->get(route('ai-plus.sharing-showcase.gallery'))
        ->assertOk();

    $html = $response->getContent();
    expect($html)->toBeString();
    expect(str_contains($html, 'showcase-gallery-voting.js'))->toBeTrue()
        ->and(str_contains($html, "{n:10,u:'CIEC',name:['Trợ lý Thiết kế Khảo sát Trường học','School Survey Design Assistant']"))->toBeTrue()
        ->and(str_contains($html, 'cập nhật ngày 15/12/2026'))->toBeTrue()
        ->and(str_contains($html, 'updated 15 December 2026'))->toBeTrue();
});

test('gallery navigation links to AI+ and escapes the signed-in display name', function () {
    $response = $this->blade(
        "@include('ai-plus.sharing-showcase.gallery-navigation', ['accountName' => \$accountName])",
        ['accountName' => 'Gallery <Guest>'],
    );

    $response->assertSee('href="'.route('ai-plus.index', absolute: false).'"', false)
        ->assertSee('Back to LSTS AI+')
        ->assertSee('Signed in as')
        ->assertSee('Gallery &lt;Guest&gt;', false)
        ->assertDontSee('Gallery <Guest>', false);
});

test('gallery votes are private, unique, limited to three and replaceable', function () {
    $user = User::factory()->create();
    $votes = route('ai-plus.sharing-showcase.gallery.votes');
    $this->actingAs($user);

    $this->getJson($votes)->assertExactJson(['selected' => []]);
    foreach ([1, 1, 2, 12] as $agent) {
        $this->putJson($votes, ['agent_number' => $agent, 'selected' => true])->assertOk();
    }
    $this->getJson($votes)->assertExactJson(['selected' => [1, 2, 12]]);
    $this->putJson($votes, ['agent_number' => 2, 'selected' => true])->assertOk();
    $this->putJson($votes, ['agent_number' => 3, 'selected' => true])
        ->assertConflict()->assertExactJson(['selected' => [1, 2, 12], 'code' => 'vote_limit']);
    $this->putJson($votes, ['agent_number' => 13, 'selected' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('agent_number');
    $this->putJson($votes, ['agent_number' => 1, 'selected' => false])
        ->assertOk()->assertExactJson(['selected' => [2, 12]]);
    $this->putJson($votes, ['agent_number' => 3, 'selected' => true])
        ->assertOk()->assertExactJson(['selected' => [2, 3, 12]]);

    $this->actingAs(User::factory()->create())->getJson($votes)->assertExactJson(['selected' => []]);
    $this->putJson($votes, ['agent_number' => 2, 'selected' => true])->assertOk();
    $this->actingAs($user)->getJson($votes)->assertExactJson(['selected' => [2, 3, 12]]);
});

test('gallery voting requires sign-in and AI policy acceptance', function () {
    $votes = route('ai-plus.sharing-showcase.gallery.votes');
    $payload = ['agent_number' => 1, 'selected' => true];

    $this->getJson($votes)->assertUnauthorized();
    $this->putJson($votes, $payload)->assertUnauthorized();
    $this->actingAs(User::factory()->withoutAiPolicyAcceptance()->create());
    $this->get($votes)->assertRedirect(route('ai-plus.policy-acceptance.show'));
    $this->put($votes, $payload)->assertRedirect(route('ai-plus.policy-acceptance.show'));
});

test('only administrators can view the aggregate results for all gallery stations', function () {
    $resultsUrl = route('admin.showcases.gallery-voting-results');
    $votesUrl = route('ai-plus.sharing-showcase.gallery.votes');
    $this->get($resultsUrl)->assertRedirect(route('login.local.form'));

    $first = User::factory()->create();
    $second = User::factory()->create();
    $this->actingAs($first)->get($resultsUrl)->assertForbidden();
    foreach ([1, 12] as $agent) {
        $this->putJson($votesUrl, ['agent_number' => $agent, 'selected' => true])->assertOk();
    }
    $this->actingAs($second)
        ->putJson($votesUrl, ['agent_number' => 12, 'selected' => true])->assertOk();

    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->get(route('admin.showcases.index'))->assertOk()->assertSee($resultsUrl, false);
    $this->get($resultsUrl)->assertOk()
        ->assertViewHas('totalHearts', 3)
        ->assertViewHas('participants', 2)
        ->assertViewHas('results', fn ($results) => $results->count() === 12
            && $results->pluck('number')->all() === [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]
            && $results->firstWhere('number', 10)['name'] === 'Trợ lý Thiết kế Khảo sát Trường học'
            && $results->pluck('hearts')->all() === [2, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0])
        ->assertDontSee($first->name)
        ->assertDontSee($second->name);

    $this->actingAs($second)
        ->putJson($votesUrl, ['agent_number' => 12, 'selected' => false])->assertOk();
    $this->actingAs($admin)->get($resultsUrl)->assertOk()
        ->assertViewHas('totalHearts', 2)
        ->assertViewHas('participants', 1);
});
