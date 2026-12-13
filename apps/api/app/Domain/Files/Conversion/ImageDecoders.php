<?php

namespace App\Domain\Files\Conversion;

use App\Support\Registry\NamedRegistry;

/**
 * Registr dekodérů obrázků pro převod na JPEG (#1961).
 *
 * @extends NamedRegistry<ImageDecoder>
 */
final class ImageDecoders extends NamedRegistry
{
    /** Dekodér, který čte daný typ obsahu; `null` = soubor není převoditelný obrázek. */
    public function for(string $mime): ?ImageDecoder
    {
        foreach ($this->all() as $decoder) {
            if (in_array($mime, $decoder->mimes(), true)) {
                return $decoder;
            }
        }

        return null;
    }

    protected function kind(): string
    {
        return 'Dekodér obrázku';
    }

    protected function type(): string
    {
        return ImageDecoder::class;
    }
}
