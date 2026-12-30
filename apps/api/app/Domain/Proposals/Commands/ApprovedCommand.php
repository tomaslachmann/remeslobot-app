<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\SendTimeOffer;

/**
 * Schválený odložený příkaz, jak ho exekutor předá modulu příkazu: firma návrhu, kdo souhlasil,
 * otisk obsahu a odpověď, se kterými souhlasil, a podpis zařízení (je-li). Aktéra si z toho
 * volí modul ({@see DeferredCommand::actor()}).
 */
final readonly class ApprovedCommand
{
    /**
     * @param  array<string, mixed>  $input  vstup uložený v obsahu návrhu, beze změny
     * @param  array<string, mixed>  $answer  uložená odpověď řemeslníka
     */
    public function __construct(
        public string $companyId,
        public string $approvedBy,
        public string $proposalId,
        public string $payloadHash,
        public SubjectRef $subject,
        public array $input,
        public array $answer,
        public string $idempotencyKey,
        public ?string $signature = null,
    ) {}

    /** Řekl člen na kartě, že zpráva zákazníkovi má odejít hned ({@see SendTimeOffer})? Dohoda to říct nemůže. */
    public function sentNow(): bool
    {
        return ($this->answer[SendTimeOffer::ANSWER] ?? null) === SendTimeOffer::NOW && ! Answer::byAgreement($this->answer);
    }

    /** Odložil člen zprávu zákazníkovi na začátek doby zpráv? */
    public function deferred(): bool
    {
        return isset($this->answer[SendTimeOffer::ANSWER]) && $this->answer[SendTimeOffer::ANSWER] !== SendTimeOffer::NOW;
    }

    /**
     * Zpráva, kterou zařízení podepsalo při souhlasu ({@see ProposalSignature}): vnitřní akce
     * s `RequiresSignature` ji vrací ze `signedMessage` a spouští se s {@see $signature}.
     */
    public function signedMessage(): string
    {
        return ProposalSignature::message($this->companyId, $this->proposalId, $this->payloadHash, $this->answer);
    }
}
