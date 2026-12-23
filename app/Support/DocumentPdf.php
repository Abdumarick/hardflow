<?php

namespace App\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class DocumentPdf
{
    public static function preview(View $view, string $name): View|Response
    {
        return request()->boolean('download') ? self::download($view, $name) : $view;
    }

    public static function qr(string $url): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(320), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($url));
    }

    public static function download(View $view, string $name, bool $thermal = false): Response
    {
        $html = $view->with(['pdf' => true, 'thermal' => $thermal])->render();
        $paper = 'a4';
        if ($thermal) {
            // Measure each copy so a short receipt doesn't print a whole blank roll.
            $width = 80 * 72 / 25.4;
            $height = 0;
            $measure = Pdf::loadHTML($html)->setPaper([0, 0, $width, 14000]);
            $measure->getDomPDF()->setCallbacks([[
                'event' => 'end_frame',
                'f' => static function ($frame) use (&$height) {
                    if ($frame->get_node()->nodeName === 'footer') {
                        $height = max($height, $frame->get_position('y') + $frame->get_margin_height());
                    }
                },
            ]]);
            $measure->render();
            unset($measure);
            $paper = [0, 0, $width, $height > 0 ? min(14000, ceil($height) + 14) : 842];
        }

        return Pdf::loadHTML($html)->setPaper($paper)
            ->download(Str::slug($name).'.pdf')->header('Cache-Control', 'private, no-store');
    }
}
