<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class AiPlusGuideDocumentController extends Controller
{
    /** @var array<string, string> */
    private const DOCUMENTS = [
        'user-guide' => 'CIEC_AI+_User_Guide.pdf',
        'tutorial' => 'CIEC_AI+_Tutorial_Tao_Agent_Dau_Tien.pdf',
    ];

    public function show(string $guide): BinaryFileResponse
    {
        $filename = self::DOCUMENTS[$guide] ?? null;
        abort_unless(is_string($filename), 404);

        $path = resource_path('training/'.$filename);
        abort_unless(is_file($path), 404);

        $response = response()->file($path, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename);

        return $response;
    }
}
