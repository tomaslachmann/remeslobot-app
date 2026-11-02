<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Actor;

/**
 * Schválený odložený příkaz, jak ho exekutor předá modulu příkazu. Aktérem je řemeslník,
 * který souhlasil; podpis zařízení je ten, kterým souhlas podepsal (je-li).
 */
final readonly class ApprovedCommand
{
    /**
     * @param  array<string, mixed>  $input  vstup uložený v obsahu návrhu, beze změny
     */
    public function __construct(
        public Actor $actor,
        public string $proposalId,
        public array $input,
        public string $idempotencyKey,
        public ?string $signature = null,
    ) {}
}
