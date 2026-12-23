<?php

namespace App\Domain\Proposals\PersonErasure\References;

use App\Support\Registry\NamedRegistry;

/**
 * Registr věcí člověka, na které karty odkazují svým ID ({@see CardReference}).
 *
 * @extends NamedRegistry<CardReference>
 */
final class CardReferences extends NamedRegistry
{
    public const string TAG = 'proposals.erasure.card_references';

    protected function kind(): string
    {
        return 'Odkaz karty na věc člověka';
    }

    protected function type(): string
    {
        return CardReference::class;
    }
}
