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
