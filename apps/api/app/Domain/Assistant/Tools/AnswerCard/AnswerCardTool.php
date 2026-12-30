<?php

namespace App\Domain\Assistant\Tools\AnswerCard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\OutcomeDelivery;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na kartu větou (#1604, #1809; zakladatel 6. 12. 2026: „Ano, všechny karty“): `answer_card(proposal_id, said,
 * answer?)`. Řemeslník řekne Báře „jo, pošli to“, „ne, tohle nechci“ nebo „dej mu radši čtvrtek“ a Bára zapíše na kartu
 * touž odpověď, jakou by dal ťuknutím: jednu z odpovědí, které karta nabízí (`answer_choices` v `open_proposals`), nebo
 * bez ní jeho vlastní slova ({@see AnswerCardBySentence}). Příkaz karty provede vykonavatel mimo tah stejně jako po
 * ťuknutí; nástroj sám nic neprovádí ani neposílá. Na výsledek krátce počká ({@see CardOutcomeWait}, #1821) a tah si ho
 * vezme jako vstup; když se nedočká, řekne modelu po pravdě, že ho ještě nezná. Které karty větou jdou a s jakými
 * odpověďmi, říká druh a obsah karty ({@see ProposalTypes::sentenceAnswersOf()}); nástroj se podle druhu nevětví.
 *
 * Kterou kartu a kterou odpověď myslí, posoudí model (ADR 0049 zásada 6); dvě karty a nejasná věta jsou otázka modelu.
 * Kód hlídá, že karta je ve firmě tahu a uživatel ji vidí ({@see ProposalSubjects}), že vznikla dřív, než to napsal,
 * a že je v rozhovoru na řadě ({@see CardInReach}), že `said` jsou doslova jeho slova z tahu ({@see HisWordsInTurn}: ne text od systému
 * ani zapsaný za něj, ne slova zákazníka) a co hlídá akce (čeká, druh odpověď větou dovolí, odpověď je jedna z nabízených,
 * souhlas s kartou s podpisem bez podpisu neprojde a místo něj se zapíše žádost o podpis, #1810). Karta, která už nečeká, nic nezapíše a model dostane její stav.
 * Krok v deníku tahu nese kartu a příkaz ({@see ToolOutcome::$proposalId}). Jen režim řemeslníka (`ToolModeSidesTest`).
 */
final readonly class AnswerCardTool implements TurnTool
{
    public const string NAME = 'answer_card';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpoví na kartu, která na něj čeká (mezi open_proposals s answer_choices), třeba „jo, pošli to“ nebo „ne, tohle nechci“. '
        .'Zapíšeš tím na kartu jeho odpověď stejně, jako kdyby ťukl, a dál se stane totéž co po ťuknutí. '
        .'Jen když jeho slova odpovídají na to, na co se karta ptá: nový pokyn, dotaz nebo poznámka k jiné věci odpovědí není, ani když se týká stejného člověka. '
        .'Když chce totéž jinak (jiný čas, částku nebo znění, třeba „ne, radši v devět“) a karta nemá answer_own_words, chce novou verzi a stará nesmí čekat vedle ní. '
        .'U věci s yours: true starou nejdřív vezmi zpátky přes withdraw_proposal a pak připrav novou; když nástroj starou nahradí sám, withdraw_proposal nevolej a decline nezapisuj. '
        .'U věci s yours: false zpátky nic nevezmeš: zapiš decline s jeho slovy a pak připrav novou verzi. '
        .'Když odpovídá, jakou slevu dát z nabídky, v procentech nebo v korunách, zavolej místo tohohle discount_quote. '
        .'Když na něj čeká víc karet a z jeho slov nepoznáš kterou, zeptej se ho. '
        // TODO(#1785): na telefonu bez podpisu zařízení (Android) Face ID ani kód nenabídne.
        .'U karty s requires_signature souhlas větou kartu neschválí: telefon mu sám nabídne Face ID nebo kód; odmítnout větou jde.';

    private const string PROPOSAL_DESCRIPTION = 'ID karty z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle kartě, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle karty.';

    private const string ANSWER_DESCRIPTION = 'Jedna z answer_choices té karty, beze změny. Vynech jen u karty s answer_own_words, když řekne víc než jednu z nich (třeba jiný čas nebo podmínku): na kartu se pak zapíšou jeho slova. '
        // TODO(#746): bez evalu.
        .'Když karta nabízí víc souhlasů, liší se tím, kdy zpráva odejde: send_at „now“ je hned, send_at s časem je odklad na send_later. Souhlas bez času („jo, pošli“) je první z nich, „pošli to hned“ je ten s „now“.';

    /**
     * Po zápisu, když výsledek karty do jeho rozhovoru nepřijde ({@see OutcomeDelivery::Unreported}): nic dokončeného netvrdí.
     * Bez slovníku mechaniky (rozhodnutí zakladatele 9. 12. 2026, review #2153). TODO(#746): bez evalu.
     */
    public const string ANSWERED = 'Odpověď řemeslníka (%s) je zapsaná a tahle věc už na něj nečeká. Co z ní plyne, proběhne samo a může se to nepovést; výsledek tady nedostaneš. Řekni mu, co jsi zapsala, a netvrď, že se to provedlo.';

    /** Karta je vyřízená příkazem (`%2$s`) a výsledek dostane tah jako vstup (#1821). */
    public const string SETTLED = 'Odpověď řemeslníka (%1$s) je zapsaná a vyřízená příkazem %2$s. Jestli se to povedlo, nebo proč ne, dostaneš jako nový vstup k téhle věci: řekni mu to jednou a po pravdě podle něj, nic nepřidávej.';

    /** Karta bez příkazu: odpověď je jen zapsaná, sama nic neprovedla (#1821); výjimku, co odmítnutí zahodilo (`UndoesOnRefusal`), nese výsledek karty jako vstup tahu. TODO(#746): bez evalu. */
    public const string SETTLED_WITHOUT_COMMAND = 'Odpověď řemeslníka (%s) je zapsaná a vyřízená. Sama nic neprovedla ani neodeslala; výjimka je jen to, co jako zahozené uvádí nový vstup k téhle věci: to mu řekni po pravdě. Co z odpovědi plyne dál, proběhne samo. Řekni mu, co jsi zapsala, a nic nedomýšlej.';

    /** Karta bez příkazu, jejíž odpověď se předává zákazníkovi ({@see RelayedAnswers::toCustomer()}): jestli a jak předání dopadne, tah neví (#1821). */
    public const string SETTLED_RELAYED = 'Odpověď řemeslníka (%s) je zapsaná a vyřízená. Sama nic neprovedla. Jeho slova jsou určená k předání zákazníkovi, ale jestli a jak předání dopadne, v tomhle tahu nevíš. Řekni mu, co jsi zapsala, a netvrď, že zákazník už něco dostal.';

    /** Totéž, když odpověď předá navazující tah a nic mu nebrání ({@see CustomerFollowUp::obstacle()}): tah ví, kdo je odesílatel (#1819). Čeká na schválení zakladatele. */
    public const string SETTLED_RELAYS = 'Odpověď řemeslníka (%s) je zapsaná a vyřízená. Sama nic neprovedla. Zákazníkovi ji podle jeho slov napíšeš hned po tomhle sama v samostatné zprávě: teď pro to nic dalšího nevolej a žádnou zprávu mu nepřipravuj. Předáš jen tuhle odpověď. Jestli mu řemeslník chtěl napsat ještě něco jiného, to v ní nebude a samo neodejde: řekni mu to. Jak to dopadne, v tomhle tahu nevíš. Řekni mu, co jsi zapsala a že to zákazníkovi předáš, a netvrď, že zákazník už něco dostal.';

    /** Výsledek do stropu čekání nepřišel: tah ho nezná a dostane ho až další tah (#1821). */
    public const string PENDING = 'Odpověď řemeslníka (%s) je zapsaná a tahle věc už na něj nečeká. Jak to dopadlo, zatím nevíš: ještě to probíhá a může se to nepovést. Řekni mu, co jsi zapsala, a netvrď, že se to provedlo. Výsledek dostaneš jako nový vstup, až přijde.';

    public const string OWN_WORDS = 'jeho slova';

    /** Totéž pro ID, které neexistuje, kartu jiné firmy i kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = 'Tuhle kartu tu nevidím, nic se nezapsalo.';

    /**
     * Karta vznikla v tomhle tahu nebo až po jeho zprávě, řemeslník ji neviděl (review #1812 B1, #1854 S1): jeho věta na ni
     * neodpovídala. Co Bára smí udělat bez ukázání, řídí dohody (ADR 0049 zásada 11), ne tenhle nástroj.
     */
    public const string NOT_SEEN = 'Tahle karta vznikla až po tom, co tohle napsal, takže na ni neodpovídal. Nic se nezapsalo; karta čeká na jeho odpověď.';

    public const string NOT_BY_SENTENCE = 'Tahle karta se takhle nevyřizuje, odpoví na ni sám na kartě. Nic se nezapsalo.';

    /**
     * Věc, kterou jeho slova v rozhovoru zavřou jiným nástrojem ({@see ClosableInConversationType::closesInConversation()}): živě
     * PR #2361 Bára řemeslníka po {@see self::NOT_BY_SENTENCE} poslala odpovědět do aplikace, i když to šlo zapsat hned. TODO(#746): bez evalu.
     */
    public const string CLOSES_ELSEWHERE = 'Tuhle věc jeho slovy vyřídíš přes '.CloseHandoffTool::NAME.', ne tady: zavolej ho teď se stejným proposal_id a jeho slovy. Zatím se nic nezapsalo a řemeslník kvůli tomu nic dalšího dělat nemusí.';

    public const string INVALID_ANSWER = 'Tahle karta takovou odpověď nemá, nic se nezapsalo. Vyber jednu z jejích answer_choices; když nevíš, co chce, zeptej se ho.';

    /** Souhlas větou kartu s podpisem neschválí, zapíše žádost ({@see RequestSignature}, ADR 0049 z. 7); bez slovníku mechaniky (review #2153). TODO(#1785): na telefonu bez podpisu zařízení (Android) Face ID ani kód nenabídne. */
    public const string SIGNATURE_REQUESTED = 'Ano řemeslníka chce ještě potvrzení v telefonu: telefon mu sám nabídne Face ID nebo kód. Nic se neprovedlo, dokud to v telefonu nepotvrdí. Řekni mu: „'.CardAnswerHints::IN_PHONE.'“';

    /** Karta už nečeká: její stav a stav termínů, na které odkazuje, jako JSON. U vypršelé karty termínu nabídne novou (#1599). */
    public const string NOT_WAITING = 'Tahle karta už na něj nečeká, nic se nezapsalo. Jak to s ní je: %s. Řekni mu po pravdě, jak to je. Když šlo o termín, karta vypršela a on termín pořád chce, nabídni mu, že zákazníkovi čas nabídneš znovu přes '.OfferAppointmentTool::NAME.'.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    public function __construct(
        private Actions $actions,
        private ProposalWithdrawal $cards,
        private ProposalSubjects $subjects,
        private ProposalTypes $types,
        private HisWordsInTurn $words,
        private CardOutcomeWait $outcomes,
        private RelayedAnswers $relayed,
        private CardInReach $reach,
        private CustomerFollowUp $followUp,
    ) {}

    /**
     * Jak výsledek nástroje odpověď pojmenuje: vybraná odpověď karty jako JSON, nebo {@see self::OWN_WORDS}.
     *
     * @param  array<string, mixed>|null  $choice
     */
    public static function answerLabel(?array $choice): string
    {
        return $choice === null ? self::OWN_WORDS : json_encode($choice, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'proposal_id' => ['type' => 'string', 'description' => self::PROPOSAL_DESCRIPTION],
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'answer' => ['type' => 'object', 'description' => self::ANSWER_DESCRIPTION],
            ],
            'required' => ['proposal_id', 'said'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): řemeslník to řekl sám, potvrzení nepotřebuje. */
    public function riskType(): string
    {
        return AnswerCardBySentence::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Odpověď je objekt (brána ověřila schéma); prázdný objekt jsou jeho vlastní slova. Seznam místo objektu není žádná z nabízených.
        $answer = $call->input['answer'] ?? null;
        $choice = is_array($answer) && $answer !== [] ? array_filter($answer, is_string(...), ARRAY_FILTER_USE_KEY) : null;
        $said = is_string($call->input['said'] ?? null) ? trim($call->input['said']) : '';
        $card = $this->visibleCard($run, $call->input['proposal_id'] ?? null);
        if ($card === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }

        // Obnova tahu kontroly stavu přeskočí: odpověď pod tímto klíčem už je zapsaná.
        $done = $this->actions->completed($run->actor(), AnswerCardBySentence::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->answered($run, $done, $card, $choice);
        }
        if (! in_array($card->status, ProposalStatus::open(), true)) {
            return ToolOutcome::error(sprintf(self::NOT_WAITING, $this->state($run, $card)));
        }
        $heard = $this->words->heard($run, $said);
        $beyond = $heard === null ? null : $this->reach->refusal($run, $card, $heard['at']);
        if ($heard === null || $beyond !== null) {
            // Odmítnutí nese kartu: když se Bára hned po něm jen doptá, je jeho další věta odpověď na ni ({@see CardInReach}).
            $refused = $beyond === null ? ToolOutcome::error(self::NOT_HIS_WORDS) : ToolOutcome::error($beyond)->about($card->id);

            // Obě odmítnutí platí jen o slovech tohoto tahu, proto se do paměti nástrojů neuloží: přehrané v dalším tahu by
            // tvrdilo o nové otázce, že kartu nepředložila, a o nové větě, že ji neřekl (živě #2311 k6: „Ano.“ už nezapsala).
            return $refused->inAnswer();
        }

        $result = $this->actions->run($run->actor(), new AnswerCardBySentence($card->id, $choice, $said, $heard['messages'], awaitedInTurn: true, entryId: $heard['entry_id']), $run->idempotencyKey);
        if ($result->rejectionCode('') === 'signature_required') {
            // Klíč jednoho volání nejde použít pro jinou akci, ani po odmítnutí: žádost má odvozený.
            $result = $this->actions->run($run->actor(), new RequestSignature($card->id, $said), $run->idempotencyKey.':signature');

            // Karta po žádosti dál čeká a Bára o ní právě mluví: zůstává na řadě ({@see CardInReach}, review #2336 kolo 3 S1).
            return $result->ok() ? new ToolOutcome(self::SIGNATURE_REQUESTED, actionInvocationId: $result->invocationId, proposalId: $card->id, cards: new ToolCards(presentedIds: [$card->id])) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result))->about($card->id);
        }

        return $result->ok() ? $this->answered($run, $result, $card, $choice) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result))->about($card->id);
    }

    /**
     * Po zápisu počká na výsledek karty ({@see CardOutcomeWait}) a řekne, co ví. Jak to dopadlo, nese vstup, který tah
     * dostane hned po tomhle kole; výsledek nástroje říká jen, jestli karta vedla na příkaz. Krok v deníku nese kartu.
     *
     * @param  array<string, mixed>|null  $choice
     */
    private function answered(ToolRun $run, Result $result, Proposal $card, ?array $choice): ToolOutcome
    {
        $answer = self::answerLabel($choice);
        $text = match ($this->outcomes->await($run->turn, $card->id)) {
            OutcomeDelivery::Reported => $this->settled($run, $card, $answer),
            OutcomeDelivery::Pending => sprintf(self::PENDING, $answer),
            OutcomeDelivery::Unreported => sprintf(self::ANSWERED, $answer),
        };

        return new ToolOutcome($text, actionInvocationId: $result->invocationId, proposalId: $card->id);
    }

    /**
     * Vyřízená karta: na jaký příkaz vedla (stejně jako ho dostal vykonavatel), nebo že sama nic neprovedla, a jestli se
     * jeho odpověď předává zákazníkovi (fakt karty, stejné pravidlo jako navazující tah).
     */
    private function settled(ToolRun $run, Proposal $card, string $answer): string
    {
        [$command, $relayed, $relays] = CompanyContext::run($run->turn->companyId, function () use ($card): array {
            $card->refresh();
            try {
                $command = $this->types->get($card->type)->settle($card)->command?->name;
            } catch (Rejection) {
                $command = null;
            }

            $relayed = $this->relayed->toCustomer($card);

            // Bez příkazu předává odpověď navazující tah, pokud vznikne ({@see CustomerFollowUp::obstacle()}).
            return [$command, $relayed, $relayed && $this->followUp->obstacle($card, AssistantMode::Customer) === null];
        });

        return match (true) {
            $command !== null => sprintf(self::SETTLED, $answer, $command),
            $relays => sprintf(self::SETTLED_RELAYS, $answer),
            $relayed => sprintf(self::SETTLED_RELAYED, $answer),
            default => sprintf(self::SETTLED_WITHOUT_COMMAND, $answer),
        };
    }

    /** Proč se nic nezapsalo, po pravdě; karta, kterou mezitím vyřídil někdo jiný, řekne svůj stav. */
    private function refused(ToolRun $run, Proposal $card, Result $result): string
    {
        return match ($result->rejectionCode('')) {
            'not_answered_by_sentence' => $this->closesElsewhere($card) ? self::CLOSES_ELSEWHERE : self::NOT_BY_SENTENCE,
            'invalid_answer' => self::INVALID_ANSWER,
            'already_decided', 'withdraw_not_allowed' => sprintf(self::NOT_WAITING, $this->state($run, $card)),
            default => (string) $result->reason,
        };
    }

    /** Zavřou věc karty jeho slova v rozhovoru? Říká druh a obsah karty, stejně jako u akce zavření. */
    private function closesElsewhere(Proposal $card): bool
    {
        $type = $this->types->find($card->type);

        return $type instanceof ClosableInConversationType && $type->closesInConversation($card->payload);
    }

    /** Karta, kterou řemeslník tahu ve své firmě vidí; rozhodnutá taky, ať Bára řekne, jak to s ní je. */
    private function visibleCard(ToolRun $run, mixed $id): ?Proposal
    {
        $card = $this->cards->find($run, $id);

        return $card !== null && $this->subjects->visibleTo($card->subject_type, $card->subject_id, $run->actor()->id) ? $card : null;
    }

    /** Stav karty a termínů, na které odkazuje (stav a proč skončil), jak je teď v databázi, jako JSON pro model. */
    private function state(ToolRun $run, Proposal $card): string
    {
        return CompanyContext::run($run->turn->companyId, function () use ($card): string {
            $card->refresh();
            try {
                $ids = $this->types->find($card->type)?->appointmentIds($card) ?? [];
            } catch (Rejection) {
                $ids = [];
            }
            $appointments = $ids === [] ? [] : Appointment::query()->whereKey($ids)->get()
                ->map(fn (Appointment $appointment) => ['id' => $appointment->id, 'state' => $appointment->state->value, 'end_reason' => $appointment->end_reason?->value])->all();

            return json_encode(['card_status' => $card->status->value, 'appointments' => $appointments], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        });
    }
}
