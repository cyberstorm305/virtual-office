<?php

namespace App\Http\Controllers;

use App\Models\OfficeSetting;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class MusicQrController extends Controller
{
    public function __invoke()
    {
        $url = OfficeSetting::get('music')['url'] ?? null;
        abort_if($url === null, 404);

        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($url);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store']);
    }
}
