<?php
// Sanctum Docs - security headers.

/** @return list<string> */
function docsSecurityHeaderList(bool $isApi = false): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: SAMEORIGIN',
        'Referrer-Policy: same-origin',
    ];
    if ($isApi) {
        $headers[] = 'Cache-Control: no-store';
    }
    return $headers;
}

function docsSendSecurityHeaders(bool $isApi = false): void
{
    if (headers_sent()) {
        return;
    }
    foreach (docsSecurityHeaderList($isApi) as $h) {
        header($h);
    }
}
