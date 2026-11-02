<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Schválený odložený příkaz, jak ho exekutor předá modulu příkazu: firma návrhu, kdo souhlasil,
 * otisk obsahu, se kterým souhlasil, a podpis zařízení (je-li). Aktéra si z toho volí modul
 * ({@see DeferredCommand::actor()}).
 */
final readonly class ApprovedCommand
{
    /**
     * @param  array<string, mixed>  $input  vstup uložený v obsahu návrhu, beze změny
     */
    public function __construct(
        public string $companyId,
        public string $approvedBy,
        public string $proposalId,
        public string $payloadHash,
        public SubjectRef $subject,
        public array $input,
        public string $idempotencyKey,
        public ?string $signature = null,
    ) {}
}
