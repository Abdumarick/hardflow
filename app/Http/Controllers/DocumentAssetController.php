<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class DocumentAssetController
{
    // The production document root can be separate from the deployed application.
    private const FILES = [
        'stock' => 'stock.js',
        'layout' => 'print/sales.css',
        'documents' => 'print/sales.js',
        'preview' => 'print/modal.js',
        'qr' => 'print/qr.js',
    ];

    public static function url(string $asset): string
    {
        $path = base_path('public/'.self::FILES[$asset]);

        return route('document-assets', ['asset' => $asset, 'v' => filemtime($path)], false);
    }

    public function __invoke(string $asset): BinaryFileResponse
    {
        abort_unless(isset(self::FILES[$asset]), 404);
        $file = self::FILES[$asset];
        $type = str_ends_with($file, '.css') ? 'text/css' : 'application/javascript';

        return response()->file(base_path('public/'.$file), [
            'Content-Type' => $type.'; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
