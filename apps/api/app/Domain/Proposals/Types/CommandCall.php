<?php

namespace App\Domain\Proposals\Types;

/**
 * Odložený příkaz v obsahu návrhu: jméno modulu (`DeferredCommands`) a jeho vstup.
 */
final readonly class CommandCall
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public string $name,
        public array $input,
    ) {}
}
