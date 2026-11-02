<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use InvalidArgumentException;
use stdClass;

/**
 * Obrázek ve zprávě uživatele: typ média, odkaz do úložiště a otisk obsahu (SHA-256).
 * Obsah načte až překladač při odeslání; do záznamu volání jde jen odkaz a otisk, ne data
 * (retence, výmaz, velikost).
 */
final readonly class Image implements Block
{
    /** Typy, které umí všichni podporovaní poskytovatelé. */
    public const array MEDIA_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * @param  string  $ref  cesta v úložišti obrázků (`ai.images.disk`)
     * @param  string  $sha256  otisk obsahu, hex malými písmeny
     */
    public function __construct(
        public string $mediaType,
        public string $ref,
        public string $sha256,
    ) {
        if (! in_array($mediaType, self::MEDIA_TYPES, true)) {
            throw new InvalidArgumentException("Typ obrázku `{$mediaType}` model neumí.");
        }
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('Otisk obrázku musí být SHA-256 v hex.');
        }
    }

    public static function kind(): string
    {
        return 'image';
    }

    public function toCanonical(): array
    {
        return ['media_type' => $this->mediaType, 'ref' => $this->ref, 'sha256' => $this->sha256];
    }

    public static function fromCanonical(stdClass $block): static
    {
        return new self(
            JsonFields::string($block, 'media_type'),
            JsonFields::string($block, 'ref'),
            JsonFields::string($block, 'sha256'),
        );
    }
}
