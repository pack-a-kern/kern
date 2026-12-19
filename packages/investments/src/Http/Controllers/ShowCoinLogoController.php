<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Kern\Investments\Services\CoinLogos;
use Kern\Investments\Services\IssuerProfiles;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * `GET /api/v1/investments/coins/{coin}/logo` — a coin's logo, as kept when it was listed or added, served
 * from local disk; 404 when it has none. Its type is read from the bytes and must be one a logo is kept
 * as. The bytes' hash is its ETag, so a repeat view is a 304. Never reaches out.
 */
final class ShowCoinLogoController
{
    public function __invoke(Request $request, string $coin): Response|BinaryFileResponse
    {
        $disk = Storage::disk(IssuerProfiles::LOGO_DISK);
        $path = CoinLogos::path($coin);
        $type = $disk->exists($path) ? $disk->mimeType($path) : false;

        if (! in_array($type, CoinLogos::TYPES, true)) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        $headers = ['Cache-Control' => 'public, max-age=86400', 'ETag' => '"' . hash_file('sha256', $disk->path($path)) . '"', 'X-Content-Type-Options' => 'nosniff'];

        if (trim($request->headers->get('If-None-Match') ?? '') === $headers['ETag']) {
            return response('', Response::HTTP_NOT_MODIFIED, $headers);
        }

        return response()->file($disk->path($path), ['Content-Type' => $type, ...$headers]);
    }
}
