<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\ProposalSignature;

/**
 * Odpověď podepsaná klíčem zařízení (ADR 0038): `Actions::run` ji bez platného podpisu
 * neprovede. Jiný otisk než otisk návrhu je odmítnutí `payload_changed`. Schválení s podpisem
 * je firemní akce, která klíč zařízení jen čte (ADR 0038, vlastnictví akce). Podepsaná
 * zpráva je {@see ProposalSignature} s odpovědí přesně tak, jak ji telefon posílá. Podpis není ve vstupu
 * příkazu: po odmítnutí podpisu projde nový podpis se stejným klíčem (ADR 0038) a ověří se při každém
 * skutečném pokusu. Přehrání hotové odpovědi nic neprovede.
 */
final readonly class AnswerSignedProposal implements AlwaysConfirm, ConcernsNoCustomer, PersonalInput, RequiresSignature, WithoutArea
{
    /**
     * @param  array<string, mixed>  $answer
     */
    public function __construct(
        public string $proposalId,
        public array $answer,
        public string $payloadHash,
    ) {}

    public static function personalInput(): array
    {
        return ['answer', 'payloadHash'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return Decisions::answer($context, $this->proposalId, $this->answer, $this->payloadHash, $context->signature);
    }

    public function signedMessage(Actor $actor): string
    {
        return ProposalSignature::message($actor->companyId ?? '', $this->proposalId, $this->payloadHash, $this->answer);
    }
}
