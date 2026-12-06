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
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na kartu větou (#1604, #1809; zakladatel 6. 12. 2026: „Ano, všechny karty“): `answer_card(proposal_id, said,
 * answer?)`. Řemeslník řekne Báře „jo, pošli to“, „ne, tohle nechci“ nebo „dej mu radši čtvrtek“ a Bára zapíše na kartu
 * touž odpověď, jakou by dal ťuknutím: jednu z odpovědí, které karta nabízí (`answer_choices` v `open_proposals`), nebo
 * bez ní jeho vlastní slova ({@see AnswerCardBySentence}). Příkaz karty i navazující tah pak běží stejnou cestou jako po
 * ťuknutí; nástroj sám nic neprovádí ani neposílá. Které karty větou jdou a s jakými odpověďmi, říká druh a obsah karty
 * ({@see ProposalTypes::sentenceAnswersOf()}); nástroj ani jeho popis se podle druhu nevětví.
 *
 * Kterou kartu a kterou odpověď myslí, posoudí model (ADR 0041); dvě karty a nejasná věta jsou otázka modelu, ne větev
 * kódu. Kód hlídá, že karta je ve firmě tahu a uživatel ji vidí ({@see ProposalSubjects}), že `said` jsou doslova jeho
 * slova z tahu ({@see HisWordsInTurn}) a co hlídá akce (čeká, druh odpověď větou dovolí, odpověď je platná, souhlas
 * s kartou s podpisem bez podpisu neprojde). Karta, která už nečeká (vypršela, stažená, odpovězená), nic nezapíše a model
 * dostane její stav i stav termínů, na které odkazuje. Krok v deníku tahu nese kartu a příkaz ({@see ToolOutcome::$proposalId}).
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class AnswerCardTool implements TurnTool
{
    public const string NAME = 'answer_card';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpoví na kartu, která na něj čeká (mezi open_proposals s answer_choices), třeba „jo, pošli to“ nebo „ne, tohle nechci“. '
        .'Zapíšeš tím na kartu jeho odpověď stejně, jako kdyby ťukl, a dál se stane totéž co po ťuknutí. '
        .'Jen když jeho věta odpovídá na to, na co se karta ptá: nový pokyn, pravidlo nebo jiná věc odpovědí na kartu není, ani když se týká stejného člověka. '
        .'Když na něj čeká víc karet a z jeho slov nepoznáš kterou, zeptej se. Když se jen ptá, nevolej to.';

    private const string PROPOSAL_DESCRIPTION = 'ID karty z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle kartě, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle karty.';

    private const string ANSWER_DESCRIPTION = 'Jedna z answer_choices té karty, beze změny. Vynech jen u karty s answer_own_words, když jeho slova odpovídají přímo na její otázku, ale víc než jednou z answer_choices (třeba jiný čas nebo podmínka): na kartu se pak zapíšou jeho slova.';

    /**
     * Po zapsání: jakou odpověď (vybranou, nebo jeho slova). Co z ní plyne (příkaz karty, navazující tah), běží až potom.
     * Pokračuje {@see self::QUIET}, nebo {@see self::SAY_RECORDED} podle {@see CardAnswerWords::followUpTells()}.
     */
    public const string ANSWERED = 'Jeho odpověď (%s) je zapsaná na kartě stejně, jako kdyby ťukl, a karta na něj už nečeká. ';

    /**
     * Karta, jejíž vyřízení spustí tah v jeho rozhovoru: jedna zpráva o výsledku, až je znám (živá zkouška #1812, N2), jako
     * po ťuknutí mluví jen navazující tah. Tah smí skončit bez textu ({@see CardAnswerWords::needsWords()}).
     */
    public const string QUIET = 'Jak to dopadne, mu řekneš, až to proběhne, stejně jako po ťuknutí. Teď mu o téhle kartě nic neříkej, ani že jsi ji zapsala. Když jeho zpráva řešila jen tuhle kartu, skonči bez textu; na ostatní z jeho zprávy odpověz jako jindy.';

    /** Karta, po jejímž vyřízení mu v rozhovoru nic dalšího nepřijde (review #1812 S1): řekne mu to tenhle tah. */
    public const string SAY_RECORDED = 'Řekni mu jednou větou, že jsi to na kartu zapsala; jak to dopadlo, netvrď.';

    public const string OWN_WORDS = 'jeho slova';

    /** Totéž pro ID, které neexistuje, kartu jiné firmy i kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = 'Tuhle kartu tu nevidím, nic se nezapsalo.';

    /**
     * Kartu založil tenhle tah, řemeslník ji ještě neviděl (review #1812 B1): jeho věta byla pokyn, ne odpověď na ni.
     * Co Bára smí udělat bez ukázání, řídí dohody a brána, ne tenhle nástroj (zakladatel 5. 12. 2026: „vse je dohoda“).
     */
    public const string NOT_SEEN = 'Tuhle kartu jsi založila teď a on ji ještě neviděl, takže na ni neodpověděl. Nic se nezapsalo; čeká na jeho rozhodnutí na kartě.';

    public const string NOT_BY_SENTENCE = 'Tahle karta se takhle nevyřizuje, odpoví na ni sám na kartě. Nic se nezapsalo.';

    public const string INVALID_ANSWER = 'Tahle karta takovou odpověď nemá, nic se nezapsalo. Vyber jednu z jejích answer_choices, a když nevíš, co chce, zeptej se ho.';

    /**
     * Souhlas s kartou, která chce podpis zařízení (faktura, účet), větou neprojde (#1809 část 1; zakladatel 6. 12. 2026:
     * „Věta + Face ID“). TODO(#1810): místo odkazu na kartu žádost o podpis, kterou telefon hned nabídne.
     */
    public const string SIGNATURE_REQUIRED = 'Tuhle kartu musí schválit sám podpisem v telefonu (Face ID nebo kód), větou to nejde a nic se nezapsalo. Řekni mu, ať ji schválí na kartě.';

    /**
     * Karta už nečeká: její stav a stav termínů, na které odkazuje, jako JSON. U vypršelé karty termínu Bára nabídne,
     * že zákazníkovi čas nabídne znovu kartou z jeho věty (#1599).
     */
    public const string NOT_WAITING = 'Tahle karta už na něj nečeká, nic se nezapsalo. Jak to s ní je: %s. Řekni mu po pravdě, jak to je. Když šlo o termín, karta vypršela a on termín pořád chce, nabídni mu, že zákazníkovi čas nabídneš znovu přes '.OfferAppointmentTool::NAME.'.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    public function __construct(
        private Actions $actions,
        private ProposalWithdrawal $cards,
        private ProposalSubjects $subjects,
        private ProposalTypes $types,
        private HisWordsInTurn $words,
        private CardAnswerWords $followUps,
    ) {}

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
        // Odpověď je objekt (brána ověřila schéma); prázdný objekt jsou jeho vlastní slova.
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
        if ($card->turn_id === $run->turn->id) {
            return ToolOutcome::error(self::NOT_SEEN);
        }
        $message = is_string($said) ? $this->words->messages($run, trim($said), withoutCardAnswers: true) : null;
        if (! is_string($said) || $message === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }

        $result = $this->actions->run($run->actor(), new AnswerCardBySentence($card->id, $choice, trim($said), $message), $run->idempotencyKey);

        return $result->ok() ? $this->answered($run, $result, $card, $choice) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result));
    }

    /**
     * Krok v deníku nese kartu, na kterou Bára odpověděla, i příkaz, kterým to udělala.
     *
     * @param  array<string, mixed>|null  $choice
     */
    private function answered(ToolRun $run, Result $result, Proposal $card, ?array $choice): ToolOutcome
    {
        $answer = $choice === null ? self::OWN_WORDS : json_encode($choice, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $next = $this->followUps->followUpTells($run->turn->companyId, $card->id) ? self::QUIET : self::SAY_RECORDED;

        return new ToolOutcome(sprintf(self::ANSWERED, $answer).$next, actionInvocationId: $result->invocationId, proposalId: $card->id);
    }

    /** Proč se nic nezapsalo, po pravdě; karta, kterou mezitím vyřídil někdo jiný, řekne svůj stav. */
    private function refused(ToolRun $run, Proposal $card, Result $result): string
    {
        return match ($result->rejectionCode('')) {
            'not_answered_by_sentence' => self::NOT_BY_SENTENCE,
            'invalid_answer' => self::INVALID_ANSWER,
            'signature_required' => self::SIGNATURE_REQUIRED,
            'already_decided', 'withdraw_not_allowed' => sprintf(self::NOT_WAITING, $this->state($run, $card)),
            default => (string) $result->reason,
        };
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
