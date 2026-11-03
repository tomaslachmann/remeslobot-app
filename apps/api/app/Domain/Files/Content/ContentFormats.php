<?php

namespace App\Domain\Files\Content;

use App\Support\Registry\NamedRegistry;

/** @extends NamedRegistry<ContentFormat> */
final class ContentFormats extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Formát souboru';
    }

    protected function type(): string
    {
        return ContentFormat::class;
    }
}
