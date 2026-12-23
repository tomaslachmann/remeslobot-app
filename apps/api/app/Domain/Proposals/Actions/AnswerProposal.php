<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Proposals\Internal\Decisions;

/**
 * Odpověď řemeslníka bez podpisu zařízení. Souhlas s návrhem, který podpis vyžaduje,
 * odmítne (`signature_required`); ten jde přes {@see AnswerSignedProposal}.
 */
final readonly class AnswerProposal implements Action, AlwaysConfirm, ConcernsNoCustomer, PersonalInput
{
    /**
     * @param  array<string, mixed>  $answer
     */
    public function __construct(
        public string $proposalId,
        public array $answer,
    ) {}

    public static function personalInput(): array
    {
        return ['answer'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return Decisions::answer($context, $this->proposalId, $this->answer, null, null);
    }
}
