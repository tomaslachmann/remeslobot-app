<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\Internal\Predecessors;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SupersedableType;

/**
 * Stažení a založení nástupce jsou jeden příkaz v jedné transakci. Předchůdce, kterého řemeslník mezitím vyřídil, je
 * odmítnutí `already_decided` (model, který nahrazení chtěl, se dozví, že platí jeho rozhodnutí). S `$raiseIfDecided`
 * vznikne místo toho nová karta bez předchůdce: nahrazení, o které nikdo nežádal (karta odpovědi zákazníkovi, #1990),
 * nesmí odpověď ztratit a obnovený příkaz pod týmž klíčem dopadne stejně.
 */
final readonly class SupersedeProposal implements Action, Free, PersonalInput
{
    public function __construct(public string $predecessorId, public RaiseProposal $replacement, public bool $raiseIfDecided = false) {}

    public static function personalInput(): array
    {
        return ['replacement'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $next = $this->replacement;
        $prior = Predecessors::lock($this->predecessorId, $next, 'Nahraď jen čekající otázku ze stejného subjektu.');

        $type = app(ProposalTypes::class)->get($prior->type);
        if (! $type instanceof SupersedableType || ! $type->canSupersede($prior->payload) || ! $type->canSupersede($next->payload)) {
            throw new Rejection('supersede_not_allowed', 'Tento obsah otázky nelze nahradit.');
        }

        if ($this->raiseIfDecided && $prior->status !== ProposalStatus::Pending) {
            return $next->insert($context);
        }
        // Stažení předchůdce jako každé stažení parťákem, i s důvodem bez člověka ({@see WithdrawProposal}, #1717 A3).
        (new WithdrawProposal($prior->id))->handle($context);

        return $next->insert($context, $prior);
    }
}
