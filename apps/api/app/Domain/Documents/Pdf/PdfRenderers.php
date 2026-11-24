<?php

namespace App\Domain\Documents\Pdf;

use App\Support\Registry\NamedRegistry;

/**
 * Registr adaptérů renderu PDF podle jména.
 *
 * @extends NamedRegistry<PdfRenderer>
 */
final class PdfRenderers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Render PDF';
    }

    protected function type(): string
    {
        return PdfRenderer::class;
    }
}
