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
use App\Domain\Assistant\Tools\AnswerCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\OutcomeDelivery;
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
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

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
 * Kód hlídá, že karta je ve firmě tahu a uživatel ji vidí ({@see ProposalSubjects}), že vznikla dřív, než to napsal
 * ({@see self::couldSee()}), že `said` jsou doslova jeho slova z tahu ({@see HisWordsInTurn}: ne text od systému
 * ani zapsaný za něj, ne slova zákazníka) a co hlídá akce (čeká, druh odpověď větou dovolí, odpověď je jedna z nabízených,
 * souhlas s kartou s podpisem bez podpisu neprojde a místo něj se zapíše žádost o podpis, #1810). Karta, která už nečeká, nic nezapíše a model dostane její stav.
 * Krok v deníku tahu nese kartu a příkaz ({@see ToolOutcome::$proposalId}). Jen režim řemeslníka (`ToolModeSidesTest`).
 */
final readonly class AnswerCardTool implements TurnTool
{
    public const string NAME = 'answer_card';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpoví na kartu, která na něj čeká (mezi open_proposals s answer_choices), třeba „jo, pošli to“, „ne, tohle nechci“ nebo „dej mu radši čtvrtek“. '
        .'Zapíšeš tím na kartu jeho odpověď stejně, jako kdyby ťukl, a dál se stane totéž co po ťuknutí. '
        .'Jen když jeho slova odpovídají na to, na co se karta ptá: nový pokyn, dotaz nebo poznámka k jiné věci odpovědí není, ani když se týká stejného člověka. '
        .'Když na něj čeká víc karet a z jeho slov nepoznáš kterou, zeptej se ho. '
        // TODO(#1811): Face ID z žádosti nabídne mobil; dnes jen obnoví výpis karet.
        .'U karty s requires_signature souhlas větou kartu neschválí: zapíše se žádost o podpis a telefon mu sám nabídne Face ID nebo kód; odmítnout větou jde.';

    private const string PROPOSAL_DESCRIPTION = 'ID karty z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle kartě, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle karty.';

    private const string ANSWER_DESCRIPTION = 'Jedna z answer_choices té karty, beze změny. Vynech jen u karty s answer_own_words, když řekne víc než jednu z nich (třeba jiný čas nebo podmínku): na kartu se pak zapíšou jeho slova.';

    /** Po zápisu, když výsledek karty do jeho rozhovoru nepřijde ({@see OutcomeDelivery::Unreported}): nic dokončeného netvrdí. */
    public const string ANSWERED = 'Jeho odpověď (%s) je zapsaná na kartě stejně, jako kdyby ťukl, a karta na něj už nečeká. Co z ní plyne, proběhne stejně jako po ťuknutí a může se to nepovést; výsledek tady nedostaneš. Řekni mu, co jsi zapsala, a netvrď, že se to provedlo.';

    /** Karta je vyřízená příkazem (`%2$s`) a výsledek dostane tah jako vstup (#1821). */
    public const string SETTLED = 'Jeho odpověď (%1$s) je zapsaná na kartě a karta je vyřízená příkazem %2$s. Jestli se to povedlo, nebo proč ne, dostaneš jako nový vstup k téhle kartě: řekni mu to jednou a po pravdě podle něj, nic nepřidávej.';

    /** Karta bez příkazu: odpověď je jen zapsaná, sama nic neprovedla (#1821). */
    public const string SETTLED_WITHOUT_COMMAND = 'Jeho odpověď (%s) je zapsaná na kartě a karta je vyřízená. Sama odpověď nic neprovedla ani neodeslala; co s ní bude dál, proběhne stejně jako po ťuknutí. Řekni mu jen, co jsi zapsala.';

    /** Karta bez příkazu, jejíž odpověď se předává zákazníkovi ({@see RelayedAnswers::toCustomer()}): jestli a jak předání dopadne, tah neví (#1821). */
    public const string SETTLED_RELAYED = 'Jeho odpověď (%s) je zapsaná na kartě a karta je vyřízená. Sama odpověď nic neprovedla. Jeho slova jsou určená k předání zákazníkovi, ale jestli a jak předání dopadne, v tomhle tahu nevíš. Řekni mu, co jsi zapsala, a netvrď, že zákazník už něco dostal.';

    /** Výsledek do stropu čekání nepřišel: tah ho nezná a dostane ho až další tah (#1821). */
    public const string PENDING = 'Jeho odpověď (%s) je zapsaná na kartě a karta na něj už nečeká. Jak to dopadlo, zatím nevíš: ještě to probíhá a může se to nepovést. Řekni mu, co jsi zapsala, a netvrď, že se to provedlo. Výsledek dostaneš jako nový vstup, až přijde.';

    public const string OWN_WORDS = 'jeho slova';

    /** Totéž pro ID, které neexistuje, kartu jiné firmy i kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = 'Tuhle kartu tu nevidím, nic se nezapsalo.';

    /**
     * Karta vznikla v tomhle tahu nebo až po jeho zprávě, řemeslník ji neviděl (review #1812 B1, #1854 S1): jeho věta na ni
     * neodpovídala. Co Bára smí udělat bez ukázání, řídí dohody (ADR 0049 zásada 11), ne tenhle nástroj.
     */
    public const string NOT_SEEN = 'Tahle karta vznikla až po tom, co tohle napsal, takže na ni neodpovídal. Nic se nezapsalo; karta čeká na jeho odpověď.';

    public const string NOT_BY_SENTENCE = 'Tahle karta se takhle nevyřizuje, odpoví na ni sám na kartě. Nic se nezapsalo.';

    public const string INVALID_ANSWER = 'Tahle karta takovou odpověď nemá, nic se nezapsalo. Vyber jednu z jejích answer_choices; když nevíš, co chce, zeptej se ho.';

    /** Co Bára řekne, když souhlas s kartou s podpisem čeká na podpis v telefonu (#1810; schvaluje zakladatel). */
    public const string IN_PHONE = 'Potvrď mi to ještě v telefonu.';

    /** Souhlas větou kartu s podpisem neschválí, zapíše žádost ({@see RequestSignature}, ADR 0049 z. 7). TODO(#1811): Face ID nabídne mobil. */
    public const string SIGNATURE_REQUESTED = 'Tahle karta chce jeho podpis v telefonu: na kartě je teď žádost o podpis a telefon mu sám nabídne Face ID nebo kód. Nic se neschválilo ani neprovedlo, dokud to nepodepíše. Řekni mu jen: „'.self::IN_PHONE.'“';

    /** Jedna věta nástrojů, které zakládají kartu bez podpisu (#1810): odpovědět jde i větou, kartu hledat nemusí. TODO(#746): bez evalu. */
    public const string ON_CARD_OR_HERE = 'Řekni mu, že to má ke schválení; odpovědět může na kartě i tady větou, kartu hledat nemusí.';

    /** Věta nástrojů s kartou s podpisem (#1810): jen režim řemeslníka, žádost o podpis tedy vznikne s kartou. TODO(#1811), TODO(#746). */
    public const string IN_PHONE_SIGNED = 'Schválí to podpisem, který mu telefon nabídne sám, kartu hledat nemusí. Řekni mu jen: „'.self::IN_PHONE.'“';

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
        $said = $call->input['said'] ?? null;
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
        $heard = is_string($said) ? $this->words->heard($run, trim($said)) : null;
        if (! is_string($said) || $heard === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }
        if (! self::couldSee($card, $heard['at'])) {
            return ToolOutcome::error(self::NOT_SEEN);
        }

        $result = $this->actions->run($run->actor(), new AnswerCardBySentence($card->id, $choice, trim($said), $heard['messages'], awaitedInTurn: true), $run->idempotencyKey);
        if ($result->rejectionCode('') === 'signature_required') {
            // Klíč jednoho volání nejde použít pro jinou akci, ani po odmítnutí: žádost má odvozený.
            $result = $this->actions->run($run->actor(), new RequestSignature($card->id, trim($said)), $run->idempotencyKey.':signature');

            return $result->ok() ? new ToolOutcome(self::SIGNATURE_REQUESTED, actionInvocationId: $result->invocationId, proposalId: $card->id) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result));
        }

        return $result->ok() ? $this->answered($run, $result, $card, $choice) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result));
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
        [$command, $relayed] = CompanyContext::run($run->turn->companyId, function () use ($card): array {
            $card->refresh();
            try {
                $command = $this->types->get($card->type)->settle($card)->command?->name;
            } catch (Rejection) {
                $command = null;
            }

            return [$command, $this->relayed->toCustomer($card)];
        });

        return match (true) {
            $command !== null => sprintf(self::SETTLED, $answer, $command),
            $relayed => sprintf(self::SETTLED_RELAYED, $answer),
            default => sprintf(self::SETTLED_WITHOUT_COMMAND, $answer),
        };
    }

    /** Proč se nic nezapsalo, po pravdě; karta, kterou mezitím vyřídil někdo jiný, řekne svůj stav. */
    private function refused(ToolRun $run, Proposal $card, Result $result): string
    {
        return match ($result->rejectionCode('')) {
            'not_answered_by_sentence' => self::NOT_BY_SENTENCE,
            'invalid_answer' => self::INVALID_ANSWER,
            'already_decided', 'withdraw_not_allowed' => sprintf(self::NOT_WAITING, $this->state($run, $card)),
            default => (string) $result->reason,
        };
    }

    /**
     * Mohl kartu vidět, když psal slova `$said`? Jedna definice (review #1812 B1, #1854 S1): karta vznikla dřív než
     * poslední jeho zpráva tahu, ve které ta slova jsou (`$saidAt` z {@see HisWordsInTurn::heard()}), a to aspoň o celou
     * sekundu. Pokryje kartu z tohoto tahu i kartu, kterou mezitím založil kdokoli jiný (žádost o termín bez tahu, diktát,
     * souběžný tah). Oba časy jsou z hodin aplikace (`now()` při zápisu); `created_at` karty má jen celé sekundy, proto
     * se zpráva bere od začátku své sekundy: karta ze stejné sekundy jako jeho zpráva neprojde, a to je bezpečný směr
     * (na kartu, která se objevila před méně než sekundou, odpovídat nemohl).
     */
    private static function couldSee(Proposal $card, CarbonImmutable $saidAt): bool
    {
        return $card->created_at !== null && $card->created_at->lessThan($saidAt->startOfSecond());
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
