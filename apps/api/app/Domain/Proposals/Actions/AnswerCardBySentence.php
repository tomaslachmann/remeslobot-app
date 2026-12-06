<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Bára za řemeslníka odpoví na kartu podle jeho věty v rozhovoru (#1604, #1809; zakladatel 6. 12. 2026: „Ano, všechny
 * karty“): stejná odpověď, jakou by dal na kartě, tedy jedna z odpovědí, které karta nabízí (`$choice`, třeba
 * `{"option": …}` nebo `{"decision": …}`), nebo bez ní jeho vlastní slova v poli karty pro vlastní slova, a stejné
 * rozhodnutí ({@see Decisions}), takže příkaz karty provede exekutor stejně jako po ťuknutí. Kterou kartu a kterou
 * odpověď myslí, posoudil model (ADR 0041); kód hlídá, že karta patří firmě (404 pod RLS) a uživateli, čeká
 * (`already_decided`), její druh a obsah odpověď větou dovolí ({@see ProposalTypes::sentenceAnswersOf()}, ne větvení
 * podle druhu), odpověď je pro ni platná (`invalid_answer`) a souhlas, který chce podpis zařízení, bez podpisu neprojde
 * (`signature_required` v {@see Decisions}). Vedle odpovědi se uloží jeho zprávy z tahu (#830) a u vybrané odpovědi
 * i jeho slova, o která se Bára opřela (`said`); tvar odpovědi pro exekutor zůstává stejný jako po ťuknutí.
 * Třída `FreeForUser` (ADR 0041): řemeslník to řekl sám a akce sama nic neposílá, jako zavření předání (#616).
 */
final readonly class AnswerCardBySentence implements Action, ConcernsNoCustomer, FreeForUser
{
    public function __construct(
        public string $proposalId,
        /** @var array<string, mixed>|null jedna z odpovědí karty ve tvaru odpovědi z karty; `null` = jeho vlastní slova */
        public ?array $choice,
        /** Jeho slova k té kartě, doslova z tahu: u vlastních slov jsou odpovědí, u vybrané odpovědi jdou vedle ní. */
        public string $said,
        /** Všechny jeho zprávy z tahu, ve kterém to řekl: dostane je kontrola navazujícího tahu, zákazníkovi nejdou. */
        public ?string $message = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);
        $answers = app(ProposalTypes::class)->sentenceAnswersOf($proposal)
            ?? throw new Rejection('not_answered_by_sentence', 'Na tenhle návrh se větou neodpovídá.');

        if ($this->choice !== null) {
            return Decisions::answerForUser($context, $proposal->id, $this->choice, $this->message, $this->said);
        }
        $field = $answers->freeTextField ?? throw new Rejection('invalid_answer', 'Tenhle návrh vlastní slova jako odpověď nebere.');

        return Decisions::answerForUser($context, $proposal->id, [$field => $this->said], $this->message);
    }
}
