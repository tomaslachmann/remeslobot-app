<?php

namespace App\Domain\Rooms\Outbound\TemplateImages;

use App\Support\Registry\NamedRegistry;

/**
 * Registr obrázků ve zprávě podle šablony ({@see TemplateImage}).
 *
 * @extends NamedRegistry<TemplateImage>
 */
final class TemplateImages extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Obrázek zprávy šablony';
    }

    protected function type(): string
    {
        return TemplateImage::class;
    }
}
