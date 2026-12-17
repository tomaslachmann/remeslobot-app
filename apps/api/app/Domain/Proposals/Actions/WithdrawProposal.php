<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use LogicException;

/**
 * Parťák stáhne čekající návrh, když se realita změnila. Jen parťák a jen z `pending`: návrh
 * s nabídkou zrušení už čeká na řemeslníka ({@see ConfirmCancel}). Jinak `withdraw_not_allowed`,
 * rozhodnutý návrh `already_decided`. S `$anyOpen` i návrh s nabídkou zrušení: vrácení přiřazení
 * ho zruší, ať je jeho rozhodnutí jakkoli staré (#692).
 *
 * S důvodem `$withdrawal` ({@see WithdrawalReasons}, #2055) se uloží týmž příkazem a Bára ho má v rozhovoru toho,
 * za koho se stáhlo. Za koho, říká aktér akce (parťák za uživatele), ne volající. Jediné místo zápisu důvodu (sdílí ho
 * nahrazení karty upravené na kartě, {@see ReplaceEditedCard}).
 */
final readonly class WithdrawProposal implements Action, Free
{
    /**
     * @param  array{reason: string, facts: array<string, mixed>}|null  $withdrawal  důvod bez uživatele, toho doplní aktér akce
     */
    public function __construct(public string $proposalId, public bool $anyOpen = false, public ?array $withdrawal = null) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $withdrawn = Decisions::withdraw($context, $this->proposalId, $this->anyOpen ? ProposalStatus::open() : ProposalStatus::Pending, ActorKind::Assistant);
        if ($this->withdrawal !== null) {
            $for = $context->actor->assistsUser() ? (string) $context->actor->id : throw new LogicException('Kartu s důvodem stahuje parťák za uživatele.');
            Proposal::query()->whereKey($this->proposalId)->update(['withdrawal' => json_encode([...$this->withdrawal, 'for' => $for], JSON_THROW_ON_ERROR)]);
        }

        return $withdrawn;
    }
}
