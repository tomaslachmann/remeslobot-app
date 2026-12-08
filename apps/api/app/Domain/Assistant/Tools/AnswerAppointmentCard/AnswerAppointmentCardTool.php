<?php

namespace App\Domain\Assistant\Tools\AnswerAppointmentCard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AnswerAppointmentCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\Tools\AnswerAppointmentCard\Outcome\OutcomeDelivery;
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
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na kartu termínu větou (#1604, story #1597 UC-5): `answer_appointment_card(proposal_id, said, option?)`.
 * Řemeslník řekne Báře „potvrď mu to“, „odmítni to“ nebo „dej mu radši čtvrtek“ a Bára zapíše na kartu touž odpověď,
 * jakou by dal ťuknutím: vybranou možnost, nebo bez ní jeho vlastní slova ({@see AnswerCardBySentence}). Příkaz karty
 * (`confirm_appointment`, `decline_appointment`, `propose_appointment_time`) i navazující tah zákazníkovi pak běží
 * stejnou cestou jako po ťuknutí; nástroj sám nic neprovádí ani neposílá. Na výsledek karty nástroj krátce počká
 * ({@see CardOutcomeWait}, #1821) a tah si ho vezme jako vstup; když se nedočká, řekne modelu po pravdě, že ho ještě neví.
 *
 * Kterou kartu a kterou odpověď myslí, posoudí model (otevřené karty má v `open_proposals`, ADR 0041); dvě karty a
 * nejasná věta jsou otázka modelu, ne větev kódu. Kód hlídá, že karta je ve firmě tahu a uživatel ji vidí
 * ({@see ProposalSubjects}), že `said` jsou doslova jeho slova z tahu ({@see HisWordsInTurn}) a co hlídá akce (čeká,
 * obsah dovoluje odpověď větou, odpověď je platná). Karta, která už nečeká (vypršela, stažená, odpovězená), nic
 * nezapíše a model dostane její stav i stav termínu. Krok v deníku tahu nese kartu a příkaz ({@see ToolOutcome::$proposalId}).
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class AnswerAppointmentCardTool implements TurnTool
{
    public const string NAME = 'answer_appointment_card';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník tady v rozhovoru odpoví na kartu termínu, která na něj čeká (mezi open_proposals s payload.kind appointment_request nebo appointment_time), třeba „potvrď mu to“, „odmítni to“ nebo „dej mu radši čtvrtek“. '
        .'Zapíšeš tím na kartu jeho odpověď stejně, jako kdyby ťukl, a dál se stane totéž co po ťuknutí. '
        .'option: u appointment_request confirm (potvrdit), propose (chce jiný čas a vybrat ho máš ty) nebo decline (odmítnout); u appointment_time confirm (potvrdit čas z karty). '
        .'Když řekne víc než jen jednu z možností (konkrétní jiný čas, podmínku), option vynech: jeho slova se na kartu zapíšou jako jeho vlastní odpověď. '
        .'Když na něj čeká víc karet termínu a z jeho slov nepoznáš kterou, nebo nevíš, co chce, nevolej to a zeptej se ho. Když se jen ptá nebo přemýšlí nahlas, nevolej to.';

    private const string PROPOSAL_DESCRIPTION = 'ID karty z open_proposals.';

    private const string SAID_DESCRIPTION = 'Jeho slova k téhle kartě, doslova z jeho zprávy, jak je napsal, nic nepřidávej. Když ve zprávě řeší víc věcí, vezmi jen to, co se týká téhle karty.';

    private const string OPTION_DESCRIPTION = 'Možnost karty podle popisu nástroje (confirm, propose, decline). Vynech, když odpovídá vlastními slovy.';

    /**
     * Po zapsání, když výsledek karty do jeho rozhovoru nepřijde ({@see OutcomeDelivery::Unreported}): jakou odpověď
     * (možnost, nebo jeho slova). Příkaz karty a navazující tah běží až potom a můžou se nepovést, takže výsledek nic
     * dokončeného netvrdí ({@see self::NOT_DONE_YET}).
     */
    public const string ANSWERED = 'Jeho odpověď (%s) je zapsaná na kartě stejně, jako kdyby ťukl, a karta na něj už nečeká. '.self::NOT_DONE_YET;

    /** Co výsledek po zápisu řekne o tom, co bude dál: nic není hotové, jen zapsané. */
    public const string NOT_DONE_YET = 'Co z odpovědi plyne, proběhne až potom stejně jako po ťuknutí a ještě se to může nepovést (třeba když čas mezitím někdo obsadil); jak to dopadlo, uvidíš u karty a v místnosti zákazníka. Řekni mu, co jsi na kartu zapsala, ale netvrď, že je termín potvrzený, odmítnutý ani zákazníkovi nabídnutý.';

    /** Karta je vyřízená příkazem (`%2$s`) a výsledek dostane tah jako vstup (#1821). */
    public const string SETTLED = 'Jeho odpověď (%1$s) je zapsaná na kartě a karta je vyřízená příkazem %2$s. Jestli se to povedlo, nebo proč ne, dostaneš jako nový vstup s výsledkem karty (outcome): řekni mu to jednou a po pravdě podle něj, nic nepřidávej.';

    /** Karta bez příkazu (jeho vlastní slova): odpověď je jen zapsaná, sama nic neprovedla (#1821). */
    public const string SETTLED_WITHOUT_COMMAND = 'Jeho odpověď (%s) je zapsaná na kartě a karta je vyřízená. Sama odpověď nic neprovedla: zákazníkovi nic neodešlo a termín se nezměnil. Co s jeho slovy bude dál, proběhne až potom stejně jako po ťuknutí. Řekni mu jen, co jsi zapsala.';

    /** Karta bez příkazu, jejíž odpověď se předává zákazníkovi ({@see RelayedAnswers::toCustomer()}): jestli a jak předání dopadne, tah neví (#1821). */
    public const string SETTLED_RELAYED = 'Jeho odpověď (%s) je zapsaná na kartě a karta je vyřízená. Sama odpověď nic neprovedla a termín se nezměnil. Jeho slova jsou určená k předání zákazníkovi, ale jestli a jak předání dopadne, v tomhle tahu nevíš. Řekni mu, co jsi zapsala, a netvrď, že zákazník už něco dostal.';

    /** Výsledek do stropu čekání nepřišel: tah ho nezná a dostane ho až další tah (#1821). */
    public const string PENDING = 'Jeho odpověď (%s) je zapsaná na kartě a karta na něj už nečeká. Jak to dopadlo, zatím nevím: ještě to probíhá a může se to nepovést. Řekni mu, co jsi zapsala, a netvrď, že je termín potvrzený, odmítnutý ani zákazníkovi nabídnutý. Výsledek dostaneš jako nový vstup, až přijde.';

    public const string OWN_WORDS = 'jeho slova';

    /** Totéž pro ID, které neexistuje, kartu jiné firmy i kartu, kterou tenhle řemeslník vidět nesmí. */
    public const string NOT_FOUND = 'Tuhle kartu tu nevidím, nic se nezapsalo.';

    public const string NOT_BY_SENTENCE = 'Tahle karta se takhle nevyřizuje, odpoví na ni sám na kartě. Nic se nezapsalo.';

    public const string INVALID_ANSWER = 'Tahle karta takovou možnost nemá, nic se nezapsalo. Když nevíš, co chce, zeptej se ho.';

    /**
     * Karta už nečeká: její stav a stav termínu jako JSON. U vypršelé karty Bára nabídne, že zákazníkovi čas nabídne
     * znovu kartou z jeho věty (#1599).
     */
    public const string NOT_WAITING = 'Tahle karta už na něj nečeká, nic se nezapsalo. Jak to s ní je: %s. Řekni mu po pravdě, jak to je. Když vypršela a on termín pořád chce, nabídni mu, že zákazníkovi čas nabídneš znovu přes '.OfferAppointmentTool::NAME.'.';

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
                'option' => ['type' => 'string', 'description' => self::OPTION_DESCRIPTION],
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
        $option = is_string($call->input['option'] ?? null) && $call->input['option'] !== '' ? $call->input['option'] : null;
        $said = $call->input['said'] ?? null;
        $card = $this->visibleCard($run, $call->input['proposal_id'] ?? null);
        if ($card === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }

        // Obnova tahu kontroly stavu přeskočí: odpověď pod tímto klíčem už je zapsaná.
        $done = $this->actions->completed($run->actor(), AnswerCardBySentence::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->answered($run, $done, $card, $option);
        }
        if (! in_array($card->status, ProposalStatus::open(), true)) {
            return ToolOutcome::error(sprintf(self::NOT_WAITING, $this->state($run, $card)));
        }
        $message = is_string($said) ? $this->words->messages($run, trim($said)) : null;
        if (! is_string($said) || $message === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }

        // U možnosti jdou jeho slova vedle odpovědi, ať je z karty vidět, o co se Bára opřela; vlastní slova odpověď nese sama.
        [$answer, $words] = $option === null ? [['text' => trim($said)], null] : [['option' => $option], trim($said)];
        $result = $this->actions->run($run->actor(), new AnswerCardBySentence($card->id, $answer, $message, $words, awaitedInTurn: true), $run->idempotencyKey);

        return $result->ok() ? $this->answered($run, $result, $card, $option) : ToolOutcome::fromAction($result, $this->refused($run, $card, $result));
    }

    /**
     * Po zápisu počká na výsledek karty ({@see CardOutcomeWait}) a řekne, co ví. Jak to dopadlo, nese vstup od systému,
     * který tah dostane hned po tomhle kole; výsledek nástroje říká jen, jestli karta vedla na příkaz. Krok v deníku nese
     * kartu, na kterou Bára odpověděla, i příkaz, kterým to udělala.
     */
    private function answered(ToolRun $run, Result $result, Proposal $card, ?string $option): ToolOutcome
    {
        $answer = $option ?? self::OWN_WORDS;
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
