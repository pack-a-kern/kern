<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use RuntimeException;

/**
 * A download stopped because it outgrew the configured largest file (`COMPANIES_HTTP_MAX_DOWNLOAD_BYTES`) —
 * announced as larger, or grown larger as it arrived. Stopped there, so a broken or hostile file cannot fill
 * the disk the download directory shares with the rest of the installation.
 */
final class DownloadTooLarge extends RuntimeException
{
    public static function over(string $url, int $limit): self
    {
        return new self("The download from {$url} is larger than {$limit} bytes (COMPANIES_HTTP_MAX_DOWNLOAD_BYTES); stopped.");
    }
}
