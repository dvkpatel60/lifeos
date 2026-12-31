<?php
declare(strict_types=1);

/**
 * Only build chunks carry a content hash in their name, so only they can be kept without asking.
 * Everything else, including "?v=" URLs, is revalidated: a label nobody updates must not pin an old app.
 */
function life_os_static_cache(string $path): string
{
    if (str_ends_with($path, '.html')) return 'private, no-store';
    if (preg_match('~^assets/vue-spa/chunks/[^/]+-[A-Za-z0-9_-]{8}\.(?:js|css)$~D', $path)) return 'private, max-age=31536000, immutable';
    return 'private, no-cache';
}
