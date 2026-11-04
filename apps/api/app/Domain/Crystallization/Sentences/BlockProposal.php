<?php

namespace App\Domain\Crystallization\Sentences;

/**
 * Hotový blok převedený modulem druhu věty na obsah návrhu ke schválení. Hodnoty jsou
 * strukturované hodnoty slotů, jak je vrátil model (`SlotValue::$data`); prázdný slot je `null`.
 * Hotový blok nikdy nic neprovede sám, vždy jde ke schválení (ADR 0042).
 */
final readonly class BlockProposal
{
    /**
     * @param  string  $sentenceKind  druh věty, který obsah složil
     * @param  array<string, mixed>  $content
     */
    public function __construct(public string $sentenceKind, public array $content) {}
}
