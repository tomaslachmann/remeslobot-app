<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\Internal\Predecessors;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;

/**
 * Čekající karta, jejíž položky řemeslník upravil ({@see CardLineEditor}, #1490), se stáhne s důvodem
 * ({@see WithdrawalReasons}, #2055) a nad upravenými položkami ji nahradí nástupce stejnými kroky jako u nahrazení
 * otázky ({@see SupersedeProposal}): stažení a založení nástupce s odkazem na předchůdce (`supersedes_id`) jsou jeden
 * příkaz v jedné transakci. Bez nástupce (vystavení něco brání) se karta jen stáhne. Nahradit smí jen kartu téhož
 * druhu na stejném subjektu; obsah nahradit dovolí úprava položek, ne druh karty, proto bez {@see SupersedeProposal}.
 * Stahuje parťák za řemeslníka (stáhnout návrh smí jen parťák).
 */
final readonly class ReplaceEditedCard implements Action, Free, PersonalInput
{
    /**
     * @param  array{reason: string, facts: array<string, mixed>}  $withdrawal  důvod bez uživatele, toho doplní aktér akce
     */
    public function __construct(public string $predecessorId, public array $withdrawal, public ?RaiseProposal $replacement = null) {}

    public static function personalInput(): array
    {
        return ['withdrawal', 'replacement'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $next = $this->replacement;
        $prior = Predecessors::lock($this->predecessorId, $next, 'Nahraď jen čekající kartu ze stejného subjektu.');
        // Důvod stažení patří k témuž příkazu: vyřízení karty ho přečte ({@see WithdrawalReasons}).
        $withdrawn = (new WithdrawProposal($prior->id, withdrawal: $this->withdrawal))->handle($context);

        return $next === null ? $withdrawn : $next->insert($context, $prior);
    }
}
