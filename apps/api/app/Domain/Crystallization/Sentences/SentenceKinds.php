<?php

namespace App\Domain\Crystallization\Sentences;

use App\Support\Registry\NamedRegistry;

/**
 * Registr modulů druhů vět podle jména (`sentence_kind`).
 *
 * @extends NamedRegistry<SentenceKind>
 */
final class SentenceKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh věty';
    }

    protected function type(): string
    {
        return SentenceKind::class;
    }
}
