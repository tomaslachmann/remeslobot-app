<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Internal\Predecessors;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use LogicException;

/**
 * Čekající karta, jejíž položky řemeslník upravil ({@see CardLineEditor}, #1490), se stáhne s důvodem
 * ({@see WithdrawalReasons}, #2055) a nad upravenými položkami ji nahradí nástupce stejnými kroky jako u nahrazení
 * otázky ({@see SupersedeProposal}): stažení a založení nástupce s odkazem na předchůdce (`supersedes_id`) jsou jeden
 * příkaz v jedné transakci. Bez nástupce (vystavení něco brání) se karta jen stáhne. Nahradit smí jen kartu téhož
 * druhu na stejném subjektu; obsah nahradit dovolí úprava položek, ne druh karty, proto bez {@see SupersedeProposal}.
 * Stahuje parťák za řemeslníka (stáhnout návrh smí jen parťák).
 */
final readonly class ReplaceEditedCard implements Action, Free
{
    /**
     * @param  array{reason: string, facts: array<string, mixed>}  $withdrawal  důvod bez uživatele, toho doplní aktér akce
     */
    public function __construct(public string $predecessorId, public array $withdrawal, public ?RaiseProposal $replacement = null) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $next = $this->replacement;
        $prior = Predecessors::lock($this->predecessorId, $next, 'Nahraď jen čekající kartu ze stejného subjektu.');
        $withdrawn = Decisions::withdraw($context, $prior->id, ProposalStatus::Pending, ActorKind::Assistant);
        // Důvod stažení patří k témuž příkazu: vyřízení karty ho přečte ({@see WithdrawalReasons}). Za koho karta
        // odešla, říká aktér akce (parťák za uživatele), ne volající.
        $for = $context->actor->assistsUser() ? (string) $context->actor->id : throw new LogicException('Upravenou kartu stahuje parťák za uživatele.');
        $withdrawal = [...$this->withdrawal, 'for' => $for];
        Proposal::query()->whereKey($prior->id)->update(['withdrawal' => json_encode($withdrawal, JSON_THROW_ON_ERROR)]);

        return $next === null ? $withdrawn : $next->insert($context, $prior);
    }
}
