<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Bára za řemeslníka odpoví na kartu podle jeho věty v rozhovoru (#1604, #1809; zakladatel 6. 12. 2026: „Ano, všechny
 * karty“): stejná odpověď, jakou by dal na kartě, tedy jedna z odpovědí, které karta nabízí (`$choice`, třeba
 * `{"option": …}` nebo `{"decision": …}`), nebo bez ní jeho vlastní slova v poli karty pro vlastní slova, a stejné
 * rozhodnutí ({@see Decisions}), takže příkaz karty provede vykonavatel stejně jako po ťuknutí. Kterou kartu a kterou
 * odpověď myslí, posoudil model (ADR 0041, 0049 zásada 6); kód hlídá, že karta patří firmě (404 pod RLS) a uživateli,
 * čeká (`already_decided`), její druh a obsah odpověď větou dovolí ({@see ProposalTypes::sentenceAnswersOf()}, ne větvení
 * podle druhu), odpověď je doslova jedna z nabízených (`invalid_answer`: vlastní slova jdou jen přes `$said`, které nástroj
 * ověřil v jeho zprávách) a souhlas, který chce podpis zařízení, bez podpisu neprojde (`signature_required` v
 * {@see Decisions}, ADR 0049 zásada 7). Vedle odpovědi se uloží jeho zprávy z tahu (#830) a u vybrané odpovědi i jeho
 * slova, o která se Bára opřela (`said`). Třída `FreeForUser` (ADR 0041): řemeslník to řekl sám a akce sama nic neposílá.
 */
final readonly class AnswerCardBySentence implements Action, ConcernsNoCustomer, FreeForUser, PersonalInput
{
    public function __construct(
        public string $proposalId,
        /** @var array<string, mixed>|null jedna z odpovědí karty ve tvaru odpovědi z karty; `null` = jeho vlastní slova */
        public ?array $choice,
        /** Jeho slova k té kartě, doslova z tahu: u vlastních slov jsou odpovědí, u vybrané odpovědi jdou vedle ní. */
        public string $said,
        /** Všechny jeho zprávy z tahu, ve kterém to řekl: dostane je kontrola navazujícího tahu, zákazníkovi nejdou. */
        public ?string $message = null,
        /** Čeká na výsledek karty tah, který odpověď zapsal (`answer_card`, #1821)? Říká to volající. */
        public bool $awaitedInTurn = false,
        /** Záznam rozhovoru, ve kterém `said` řekl: podle něj kontrola pozdější zprávy ví, na co ta věta odpovídala (#1819). */
        public ?string $entryId = null,
    ) {}

    public static function personalInput(): array
    {
        return ['choice', 'said', 'message'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);
        $answers = app(ProposalTypes::class)->sentenceAnswersOf($proposal)
            ?? throw new Rejection('not_answered_by_sentence', 'Na tenhle návrh se větou neodpovídá.');

        $choice = $this->choice;
        if ($choice === null) {
            $field = $answers->freeTextField ?? throw new Rejection('invalid_answer', 'Tenhle návrh vlastní slova jako odpověď nebere.');

            return Decisions::answerForUser($context, $proposal->id, [$field => $this->said], $this->message, awaitedInTurn: $this->awaitedInTurn, entryId: $this->entryId);
        }
        // Shoda klíčů i hodnot bez ohledu na pořadí klíčů; hodnoty přísně (`"morning": "ano"` není `true`).
        if (! array_any($answers->choices, fn (array $offered): bool => self::sameChoice($offered, $choice))) {
            throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
        }

        return Decisions::answerForUser($context, $proposal->id, $choice, $this->message, $this->said, $this->awaitedInTurn, $this->entryId);
    }

    /**
     * @param  array<string, mixed>  $offered
     * @param  array<string, mixed>  $given
     */
    private static function sameChoice(array $offered, array $given): bool
    {
        ksort($offered);
        ksort($given);

        return $offered === $given;
    }
}
