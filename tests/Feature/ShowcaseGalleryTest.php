<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

test('the gallery link appears below the showcase introduction when the file is available', function () {
    $disk = Storage::fake('local');
    $this->actingAs(User::factory()->create());
    $index = route('ai-plus.sharing-showcase.index');
    $gallery = route('ai-plus.sharing-showcase.gallery');
    $file = 'showcase/agent-showcase-2026-12-10.html';

    $this->get($index)->assertOk()->assertDontSee($gallery, false);
    $this->get($gallery)->assertNotFound();

    $disk->put($file, '<html><title>Sample Gallery</title></html>');
    $this->get($index)
        ->assertOk()
        ->assertSeeInOrder(['Browse agents and AI projects', $gallery, 'agents shared'], false);

    $response = $this->get($gallery)
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8');

    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($response->baseResponse->getFile()->getPathname())->toBe($disk->path($file))
        ->and($response->headers->get('Content-Security-Policy'))->toStartWith('sandbox allow-scripts;');
});

test('the gallery follows the showcase sign-in and AI policy requirements', function () {
    Storage::fake('local')->put('showcase/agent-showcase-2026-12-10.html', '<html></html>');
    $gallery = route('ai-plus.sharing-showcase.gallery');

    $this->get($gallery)->assertRedirect(route('login.local.form'));
    $this->actingAs(User::factory()->withoutAiPolicyAcceptance()->create())
        ->get($gallery)
        ->assertRedirect(route('ai-plus.policy-acceptance.show'));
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
