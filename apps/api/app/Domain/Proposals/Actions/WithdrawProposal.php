<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Withdrawals\System\SystemWithdrawal;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;

/**
 * Parťák stáhne čekající návrh, když se realita změnila. Jen parťák a jen z `pending`: návrh
 * s nabídkou zrušení už čeká na řemeslníka ({@see ConfirmCancel}). Jinak `withdraw_not_allowed`,
 * rozhodnutý návrh `already_decided`. S `$anyOpen` i návrh s nabídkou zrušení: vrácení přiřazení
 * ho zruší, ať je jeho rozhodnutí jakkoli staré (#692).
 *
 * Důvod `$withdrawal` ({@see WithdrawalReasons}, #2055) se uloží týmž příkazem a Bára ho má v rozhovoru toho,
 * za koho se stáhlo. Za koho, říká aktér akce, ne volající: parťák za uživatele ten uživatel, jinak vlastník rozhovoru,
 * kde má karta místo ({@see CardConversation::owner()}); karta bez místa v rozhovoru za nikoho. Stažení bez důvodu
 * od volajícího stáhl parťák bez člověka ({@see SystemWithdrawal}, #1717 A3) a fakt `by` říká, kdo: Bára v tahu
 * uživatele (`assistant`), jinak systém (`system`).
 * Jediné místo zápisu důvodu (sdílí ho nahrazení karty upravené na kartě, {@see ReplaceEditedCard}, i nahrazení
 * otázky, {@see SupersedeProposal}).
 */
final readonly class WithdrawProposal implements Action, Free, PersonalInput
{
    /**
     * @param  array{reason: string, facts: array<string, mixed>}|null  $withdrawal  důvod bez uživatele, toho doplní aktér akce
     */
    public function __construct(public string $proposalId, public bool $anyOpen = false, public ?array $withdrawal = null) {}

    public static function personalInput(): array
    {
        return ['withdrawal'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $withdrawn = Decisions::withdraw($context, $this->proposalId, $this->anyOpen ? ProposalStatus::open() : ProposalStatus::Pending, ActorKind::Assistant);
        // Za koho a kdo, říká jednou aktér: Bára za uživatele (v jeho tahu), jinak systém za vlastníka rozhovoru karty.
        $assists = $context->actor->assistsUser();
        $for = $assists ? (string) $context->actor->id : $this->owner();
        $by = $assists ? ActorKind::Assistant : ActorKind::System;
        $withdrawal = [...($this->withdrawal ?? ['reason' => SystemWithdrawal::NAME, 'facts' => ['by' => $by->value]]), ...($for === null ? [] : ['for' => $for])];
        Proposal::query()->whereKey($this->proposalId)->update(['withdrawal' => json_encode($withdrawal, JSON_THROW_ON_ERROR)]);

        return $withdrawn;
    }

    /** Vlastník rozhovoru, kde má stahovaná karta místo; karta z místnosti nebo od kódu žádného nemá. */
    private function owner(): ?string
    {
        return app(CardConversation::class)->owner(Proposal::query()->findOrFail($this->proposalId));
    }
}
