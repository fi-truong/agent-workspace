<?php

use App\Models\User;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

test('homepage places the AI+ guide links at the far right in the requested order', function () {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('ai-plus.index'))
        ->assertOk();

    $document = new DOMDocument;
    $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $cards = $xpath->query('//section[@id="guidance"]//*[contains(concat(" ", normalize-space(@class), " "), " card ")]');

    expect($cards->length)->toBe(3)
        ->and($xpath->query('.//h3', $cards->item(0))->item(0)->textContent)->toBe('AI Policy & Guidelines')
        ->and($xpath->query('.//h3', $cards->item(1))->item(0)->textContent)->toBe('My Usage')
        ->and($xpath->query('.//h3', $cards->item(2))->item(0)->textContent)->toBe('AI+ Guides');

    $links = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " guide-resource-link ")]', $cards->item(2));

    expect($links->length)->toBe(2)
        ->and($links->item(0)->textContent)->toContain('Read the User Guide')
        ->and($links->item(0)->getAttribute('href'))->toBe(route('ai-plus.guides.download', 'user-guide'))
        ->and($links->item(1)->textContent)->toContain('Follow the Tutorial')
        ->and($links->item(1)->getAttribute('href'))->toBe(route('ai-plus.guides.download', 'tutorial'));
});

test('AI+ guide documents require sign-in and AI Policy acceptance', function () {
    foreach (['user-guide', 'tutorial'] as $guide) {
        $this->get('/ai-plus/guides/'.$guide)
            ->assertRedirect(route('login.local.form'));
    }

    foreach (['user-guide', 'tutorial'] as $guide) {
        $this->actingAs(User::factory()->withoutAiPolicyAcceptance()->create())
            ->get('/ai-plus/guides/'.$guide)
            ->assertRedirect(route('ai-plus.policy-acceptance.show'));
    }
});

test('signed-in users can open both AI+ guides as PDFs', function () {
    $this->actingAs(User::factory()->create());

    foreach ([
        'user-guide' => 'CIEC_AI+_User_Guide.pdf',
        'tutorial' => 'CIEC_AI+_Tutorial_Tao_Agent_Dau_Tien.pdf',
    ] as $guide => $filename) {
        $response = $this->get(route('ai-plus.guides.download', $guide))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
            ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
            ->and(is_file(resource_path('training/'.$filename)))->toBeTrue();
    }
});
