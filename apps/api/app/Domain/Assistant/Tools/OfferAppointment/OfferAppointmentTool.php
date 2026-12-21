<?php

namespace App\Domain\Assistant\Tools\OfferAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Dictated\TimeOrigin;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\HoldForCustomer\HoldForCustomerCommand;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;

/**
 * Termín z věty řemeslníka nabídnutý zákazníkovi (#1599, story #1597 UC-2a, cesta „zeptej se ho“):
 * `offer_appointment(said, job_id, kind, parts, text, claims)`. Řemeslník řekne „dej Novákovi středu v 9, zeptej se ho“
 * a Bára založí kartu se zprávou; po jeho ťuknutí (karta bez Face ID, zakladatel 25. 11. 2026: „Karta bez Face ID
 * (Doporučeno)“) řetěz nejdřív podrží čas za řemeslníka ({@see HoldForCustomerCommand}) a pak odešle zprávu
 * ({@see OfferedTimeMessageCommand}). Selhané podržení zprávu nepošle a zpráva bez podržení neodejde, takže zákazník
 * nikdy nedostane čas, který nikdo nedrží. Na zákazníkovo „ano“ termín potvrdí `confirm_offered_time` jako každou
 * nabídku řemeslníka. Bez karty zákazníkovi nic neodejde; třída rizika je založení návrhu. S platnou dohodou o termínech
 * kartu hned schválí dohoda ({@see CardByAgreement}, #1613 část C) a provede se tentýž řetěz jako po ťuknutí.
 *
 * Výslovný pokyn hlídá {@see HisWordsInTurn} (`said`), čas převádí {@see AgreedParts} stejně jako `record_agreed_appointment`.
 * Čas domluveného termínu i čas čekající žádosti jiného zákazníka kartu nezaloží (zakladatel 4. 12. 2026: „Odmítnout
 * a zeptat (Doporučeno)“); totéž hlídá provedení. Zákazník, kterému není kam napsat, kartu nedostane a Bára nabídne
 * zápis jako domluvený; kdo ještě nenapsal, dostane zprávu na zapsaný kontakt (#1926). Text píše Bára se zástupným místem času ({@see OfferedTimeText}) a před kartou se porovná
 * s jeho slovy jako zpráva na jeho pokyn ({@see DictationCheck}).
 *
 * Věta nad kartou říká jen komu a kdy; znění zprávy ukáže karta (#1600, #1978).
 */
final readonly class OfferAppointmentTool implements OwnAttemptLimit
{
    public const string NAME = 'offer_appointment';

    private const string DESCRIPTION = 'Nabídne zákazníkovi termín, na který se ho řemeslník chce zeptat („dej Novákovi středu v 9, zeptej se ho“). Založí kartu se zprávou; až ji řemeslník schválí, nebo ji hned schválí dohoda o termínech, čas se zákazníkovi podrží, zpráva odejde a termín čeká, až zákazník odpoví. Bez schválení zákazníkovi nic neodejde a čas nikdo nedrží. '
        .'Volej jen tehdy, když řemeslník v téhle zprávě výslovně řekne, ať se zákazníka zeptáš nebo mu čas nabídneš. Když je to s ním už domluvené, volej record_agreed_appointment. Když z jeho slov nepoznáš, jestli je to domluvené, nebo se má zákazník zeptat, nevolej nic a zeptej se: „Máš to s ním domluvené, nebo se ho mám zeptat?“ '
        .'Zakázku najdi přes search_records nebo get_record; když člověk nebo zakázka v šuplíku nejsou, nic nezakládej a řekni mu to. '
        .'kind a parts pošli stejně jako u record_agreed_appointment (den bez času je pracovní doba toho dne, zaměření bez konce doplní nastavení, u práce bez konce se zeptej „Do kdy to mám blokovat?“). '
        .'text je tvoje zpráva zákazníkovi, krátce a slušně, a zeptej se, jestli se mu čas hodí. '.CustomerVoice::ABOUT_HIM.' '.CustomerVoice::NO_OPENING.' Místo dne a hodiny dej do textu {time:1}, kód tam doplní celý čas i s předložkou („ve středu 25. listopadu v 9:00“). Den, datum, hodinu ani předložku před {time:1} sama nepiš, jinak by byl čas ve zprávě dvakrát; napiš třeba „Pan Hájek by mohl přijet {time:1} na zaměření. Hodilo by se vám to?“ Nic, co neřekl, nepřidávej. Do claims dej jeho zprávy, o které se zpráva opírá; před kartou se zpráva porovná s jeho slovy. '
        .'Když výsledek řekne, že zákazníkovi nemáš kam napsat, nic nevzniklo: řekni mu to a nabídni, že termín zapíšeš jako domluvený, až se se zákazníkem domluví sám. Když je čas obsazený domluveným termínem, řekni mu s čím a podle get_free_time mu nabídni volno. Když čas drží čekající termín jiného zákazníka, řekni mu čí a zeptej se, co s ním; tomu zákazníkovi nic nepiš.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať se zákazníka zeptáš nebo mu čas nabídneš, doslova z jeho zprávy, jak ji napsal; ne jen čas. Nic nepřidávej.';

    private const string TEXT_DESCRIPTION = 'Zpráva pro zákazníka s {time:1} místo dne a hodiny; den, datum ani hodinu jinde v textu nepiš. Odejde přesně takhle, jako tvoje zpráva.';

    public const string NOT_RAISED = 'Nic se nepřipravilo, zákazníkovi nic neodešlo. ';

    public const string READY = 'Zákazníkovi nic neodešlo a čas zatím nikdo nedrží: až to řemeslník schválí, čas se zákazníkovi podrží a zpráva odejde.';

    private const string FAILED = 'Nepodařilo se to připravit';

    public const string NO_KIND = self::NOT_RAISED.'Pošli kind a parts; když z věty nepoznáš druh, zeptej se „Zaměření, nebo práce?“';

    public const string UNREACHABLE = self::NOT_RAISED.'Tomuhle zákazníkovi teď nemáš kam napsat, takže se ho zeptat nejde. Řekni to řemeslníkovi a nabídni mu, že termín zapíšeš jako domluvený (record_agreed_appointment), až se se zákazníkem domluví sám.';

    public const string TIME_TAKEN = self::NOT_RAISED.'V tom čase už má domluvený jiný termín. Řekni mu to a podle get_free_time mu nabídni volno.';

    /** Srážka s čekajícím termínem jiného zákazníka: zakladatel 4. 12. 2026 k #1598 „Odmítnout a zeptat (Doporučeno)“. */
    public const string COLLIDES = self::NOT_RAISED.'Ten čas drží termín, který čeká na potvrzení: %s. Řekni mu, čí je, a zeptej se, co s ním; tomu zákazníkovi nic nepiš.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    /** Věta karty: komu a jaký čas se podrží; znění zprávy ukáže karta. */
    public const string CARD = 'Komu: %1$s. Podržím termín %2$s. Můžu to poslat?';

    /** Zákazník bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private Proposals $proposals, private AppointmentKinds $kinds, private ClaimKinds $claims, private HisWordsInTurn $words, private CardByAgreement $agreement) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'job_id' => ['type' => 'string', 'description' => 'ID zakázky (z search_records nebo get_record).'],
                'kind' => ['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu.'],
                'parts' => AgreedParts::schema('Dny termínu. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.'),
                'text' => ['type' => 'string', 'minLength' => 1, 'description' => self::TEXT_DESCRIPTION],
                'claims' => [
                    'type' => 'array',
                    'minItems' => 1,
                    // Stejný strop jako `draft_customer_message`: kontrola je táž.
                    'maxItems' => 10,
                    'description' => 'O co se zpráva opírá: jeho zprávy, aspoň jedna.',
                    'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->claims->side(tradesman: true))],
                ],
            ],
            'required' => ['said', 'job_id', 'kind', 'parts', 'text', 'claims'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): nástroj jen založí návrh, podrží a odešle až schválení. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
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
        // Obnovený tah: karta pod tímto klíčem už je, druhá nevznikne.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return $this->agreement->outcome($run, $raised, self::READY, self::FAILED);
        }
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NOT_RAISED.ucfirst(JobPerson::NOT_FOUND))->failedAs(AttemptFailure::Refusal);
        }
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS)->failedAs(AttemptFailure::Formal);
        }
        $card = CompanyContext::run($run->turn->companyId, fn (): array|string|ToolOutcome => $this->card($call, $run, $jobId));
        if (! is_array($card)) {
            return is_string($card) ? ToolOutcome::error($card)->failedAs(AttemptFailure::Refusal) : $card;
        }
        [$deferral, $message, $time] = $card;

        // Kontrola proti jeho slovům až nad kartou, která může vzniknout: obsazený čas ani nedosažitelný zákazník volání modelu nestojí.
        // Z kontejneru až při volání: registr rozhodnutí brány, který kontrola čte, závisí na nástrojích.
        return app(DictationCheck::class)->refusal($call, $run, $message, $time)
            ?? $this->raised($run, $this->proposals->raise($run->actor(), $run->approval($call, $deferral)));
    }

    /**
     * Karta s řetězem podržení a zprávy, znění zprávy s časem a nabízený čas pro kontrolu proti jeho slovům (vybrala ho
     * Bára z jeho slov, #2064), nebo odmítnutí cesty (text: čas, zákazník, zákaz; pokus ze stropu nespotřebuje, #2051), nebo
     * formální chyba volání; čte v kontextu firmy tahu.
     *
     * @return array{Deferral, string, FilledTime}|string|ToolOutcome
     */
    private function card(ToolCall $call, ToolRun $run, string $jobId): array|string|ToolOutcome
    {
        $kind = AppointmentKind::tryFrom(is_string($call->input['kind'] ?? null) ? $call->input['kind'] : '');
        if ($kind === null) {
            return ToolOutcome::error(self::NO_KIND)->failedAs(AttemptFailure::Formal);
        }
        $worker = TradesmanCalendar::worker($run);
        $timezone = TradesmanCalendar::timezone($run);
        $during = app(AgreedParts::class)->of($kind, $call->input['parts'] ?? null, $worker, $timezone);
        if (is_string($during)) {
            return self::NOT_RAISED.$during;
        }
        $customer = Person::query()->find(JobCustomer::of($jobId));
        if ($customer === null || ! app(ReachableRoom::class)->reaches($customer->id)) {
            return self::UNREACHABLE;
        }
        try {
            HoldForCustomerCommand::ensureFree($worker, $during);
        } catch (Rejection $rejection) {
            return $this->refused($run, $rejection->reasonCode, $rejection->data) ?? self::NOT_RAISED.$rejection->getMessage();
        }
        $draft = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $text = OfferedTimeText::card($draft, $during[0]->start, $timezone, $violation);
        if ($text === null) {
            return ToolOutcome::error((string) $violation)->failedAs(AttemptFailure::Formal);
        }
        $hold = HoldForCustomerCommand::input($jobId, $worker, $kind, array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $during));
        // Zákazníkovi, který ještě nenapsal, založí místnost (předmět karty) až nad kartou, ve které jinak nic nechybí (#1926). Neprojde-li
        // pak kontrola diktátu nebo založení karty, místnost zůstane prázdná a další pokus použije tutéž.
        $room = app(ReachableRoom::class)->open($run->actor(), $customer->id, $run->idempotencyKey);
        if ($room === null) {
            return self::UNREACHABLE;
        }
        // Zákaz platí před kartou, ať úkon bez zprávy neproběhne: nic nevznikne a Bára řekne proč, stejně jako u write_customer (#2064).
        $banned = app(CustomerBans::class)->reason($room, null);
        if ($banned !== null) {
            return self::NOT_RAISED.$banned;
        }
        $message = OfferedTimeMessageCommand::input($jobId, IsoTimeRange::instantIn($during[0]->start, $timezone), $draft, $text);

        return [new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($customer, SpokenTime::on($during[0]->start, $timezone)),
            new CommandCall(ChainCommand::NAME, ['steps' => [
                ['type' => HoldForCustomerCommand::NAME, 'input' => $hold],
                ['type' => OfferedTimeMessageCommand::NAME, 'input' => $message],
            ]]),
        ), $text, OfferedTimeText::filled($draft, $during[0]->start, $timezone, TimeOrigin::HisWords)];
    }

    /** Výsledek založení karty; čas, který mezitím někdo zabral, řekne po pravdě. */
    private function raised(ToolRun $run, Result $raised): ToolOutcome
    {
        $taken = $this->refused($run, $raised->rejectionCode(''), $raised->data);

        return $taken === null ? $this->agreement->outcome($run, $raised, self::READY, self::FAILED) : ToolOutcome::fromAction($raised, $taken);
    }

    /**
     * Proč karta nevznikla, když čas drží jiný termín ({@see RecordAgreedAppointmentTool::taken()}), nebo `null`.
     *
     * @param  array<string, mixed>  $data
     */
    private function refused(ToolRun $run, string $code, array $data): ?string
    {
        return RecordAgreedAppointmentTool::taken($code, $data, $run->turn->companyId, self::TIME_TAKEN, self::COLLIDES);
    }

    /**
     * Věta karty s celým jménem a časem; znění zprávy v ní není, ukáže ho karta.
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     */
    private function sentence(Person $customer, string $time): string
    {
        return sprintf(self::CARD, $customer->shownName() ?? self::UNNAMED, $time);
    }
}
