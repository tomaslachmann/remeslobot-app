<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Internal\Decisions;

/**
 * Stáhne nerozhodnutý návrh: parťák, když se realita změnila, nebo řemeslník, když potvrdí
 * nabídnuté zrušení schválení. Rozhodnutý návrh odmítne (`already_decided`).
 */
final readonly class WithdrawProposal implements Action
{
    public function __construct(public string $proposalId) {}

    public function handle(ActionContext $context): array
    {
        return Decisions::withdraw($context, $this->proposalId);
    }
}
