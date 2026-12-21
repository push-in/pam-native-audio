<?php

declare(strict_types=1);

namespace Pam\Native\Audio;

use InvalidArgumentException;

/**
 * @internal Source rules shared by the player and the track artwork: an
 * http(s) URL (at most 4096 bytes) or a path relative to the PAM file sandbox.
 */
final class AudioSource
{
    public static function check(string $source, string $what): string
    {
        if (preg_match('#^https?://\S+$#i', $source) === 1 && strlen($source) <= 4096) {
            return $source;
        }
        if (
            $source === ''
            || strlen($source) > 1024
            || str_starts_with($source, '/')
            || str_contains($source, '://')
            || str_contains($source, '\\')
            || preg_match('#(^|/)\.\.(/|$)#', $source) === 1
        ) {
            throw new InvalidArgumentException("{$what} must be http(s) URLs or relative sandbox paths.");
        }

        return $source;
    }
}
