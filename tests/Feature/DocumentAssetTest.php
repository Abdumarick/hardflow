<?php

namespace Tests\Feature;

use App\Http\Controllers\DocumentAssetController;
use Tests\TestCase;

class DocumentAssetTest extends TestCase
{
    public function test_stock_and_document_assets_work_without_a_web_server_public_directory_link(): void
    {
        $this->app->usePublicPath(storage_path('framework/testing/separate-root'));
        foreach (['stock' => 'stock.js', 'layout' => 'print/sales.css', 'documents' => 'print/sales.js',
            'preview' => 'print/modal.js', 'qr' => 'print/qr.js'] as $name => $file) {
            $type = $name === 'layout' ? 'text/css' : 'application/javascript';
            $response = $this->get(DocumentAssetController::url($name))->assertOk()
                ->assertHeader('Content-Type', $type.'; charset=UTF-8')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame(realpath(base_path('public/'.$file)), $response->baseResponse->getFile()->getRealPath());
        }
        $this->get('/hardflow-assets/index.php')->assertNotFound();
    }
}
