<?php

declare(strict_types=1);

namespace Pam\Native\Audio;

use InvalidArgumentException;

/**
 * What the lock screen, the media notification and Control Center show for
 * one queued item. The artwork is an https URL or a sandbox-relative image path.
 */
final readonly class TrackMetadata
{
    public function __construct(
        public string $title,
        public ?string $artist = null,
        public ?string $album = null,
        public ?string $artwork = null,
    ) {
        foreach (['title' => $title, 'artist' => $artist, 'album' => $album] as $field => $value) {
            if ($value !== null && (trim($value) === '' || strlen($value) > 512 || preg_match('//u', $value) !== 1)) {
                throw new InvalidArgumentException("Track {$field} must be non-empty UTF-8 of at most 512 bytes.");
            }
        }
        if ($artwork !== null) {
            AudioSource::check($artwork, 'Track artwork');
        }
    }

    /** @return array{title: string, artist?: string, album?: string, artwork?: string} */
    public function toWire(): array
    {
        return array_filter(
            ['title' => $this->title, 'artist' => $this->artist, 'album' => $this->album, 'artwork' => $this->artwork],
            static fn (?string $value): bool => $value !== null,
        );
    }
}
