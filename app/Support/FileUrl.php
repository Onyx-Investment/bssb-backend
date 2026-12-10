<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Facades\URL;

/**
 * Temporary signed links to private files (photos, documents, signatures).
 *
 * The signature covers only the path and query, never the scheme or host, and the link is built on
 * APP_URL. On a live server behind Apache/Nginx with SSL, a load balancer or Cloudflare, Laravel can see
 * the request as http:// even though visitors use https://. An absolute signature would then produce
 * http:// links the browser blocks as mixed content, or links that fail the signature check (403).
 * The file routes check the signature with 'signed:relative' to match.
 */
class FileUrl
{
    public static function temporary(string $route, DateTimeInterface|int $expiration, array $parameters = []): string
    {
        $path = URL::temporarySignedRoute($route, $expiration, $parameters, absolute: false);
        $root = rtrim((string) (config('app.url') ?: request()->root()), '/');

        return $root.$path;
    }
}
