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
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Bára za řemeslníka odpoví na kartu podle jeho věty v rozhovoru (#1604, story #1597 UC-5): stejná odpověď, jakou by dal
 * na kartě, tedy vybraná možnost (`{"option": …}`), nebo jeho vlastní slova (`{"text": …}`), a stejné rozhodnutí
 * ({@see Decisions}), takže příkaz karty provede exekutor stejně jako po ťuknutí. Kterou kartu a kterou odpověď myslí,
 * posoudil model (ADR 0041); kód hlídá, že karta patří firmě (404 pod RLS) a uživateli, čeká (`already_decided`),
 * její obsah odpověď větou dovoluje ({@see ClosableInConversationType::answeredBySentence()}, ne větvení podle druhu)
 * a odpověď je pro ni platná (`invalid_answer`). Vedle odpovědi se uloží jeho zprávy z tahu (#830) a u možnosti i jeho slova,
 * o která se Bára opřela (`said`); tvar odpovědi pro exekutor (`option`) zůstává stejný jako po ťuknutí.
 * Třída `FreeForUser` (ADR 0041): řemeslník to řekl sám a akce sama nic neposílá, jako zavření předání (#616).
 */
final readonly class AnswerCardBySentence implements Action, ConcernsNoCustomer, FreeForUser
{
    public function __construct(
        public string $proposalId,
        /** @var array<string, string> odpověď ve tvaru odpovědi z karty */
        public array $answer,
        /** Všechny jeho zprávy z tahu, ve kterém to řekl: dostane je kontrola navazujícího tahu, zákazníkovi nejdou. */
        public ?string $message = null,
        /** Jeho slova, podle kterých Bára vybrala možnost; u vlastních slov `null`, ta jsou odpovědí sama. */
        public ?string $said = null,
        /** Čeká na výsledek karty tah, který odpověď zapsal (`answer_appointment_card`, #1821)? Říká to volající. */
        public bool $awaitedInTurn = false,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);
        $type = app(ProposalTypes::class)->get($proposal->type);

        if (! $type instanceof ClosableInConversationType || ! $type->answeredBySentence($proposal->payload)) {
            throw new Rejection('not_answered_by_sentence', 'Na tenhle návrh se větou neodpovídá.');
        }

        return Decisions::answerForUser($context, $proposal->id, $this->answer, $this->message, $this->said, $this->awaitedInTurn);
    }
}
