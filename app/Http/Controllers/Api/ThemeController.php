<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Look\MenuImages;
use App\Services\Look\ThemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ThemeController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['ok' => true] + ThemeService::current())->header('Cache-Control', 'no-cache');
    }

    public function picture(string $sha): Response
    {
        $img = MenuImages::read($sha);
        abort_unless($img, 404);

        return response($img[0], 200, ['Content-Type' => $img[1], 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }
}
