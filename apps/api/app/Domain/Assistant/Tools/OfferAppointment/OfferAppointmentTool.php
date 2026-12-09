<?php

namespace App\Domain\Assistant\Tools\OfferAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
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
use App\Domain\Company\Persona\AssistantPersonas;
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
 * zápis jako domluvený. Text píše Bára se zástupným místem času ({@see OfferedTimeText}) a před kartou se porovná
 * s jeho slovy jako zpráva na jeho pokyn ({@see DictationCheck}).
 *
 * TODO(#1600): mobil zatím kartu ukáže jen větou karty, proto nese celé znění zprávy; čas termínu na kartě doplní #1600.
 */
final readonly class OfferAppointmentTool implements OwnAttemptLimit
{
    public const string NAME = 'offer_appointment';

    private const string DESCRIPTION = 'Nabídne zákazníkovi termín, na který se ho řemeslník chce zeptat („dej Novákovi středu v 9, zeptej se ho“). Založí kartu se zprávou; až ji řemeslník schválí, nebo ji hned schválí dohoda o termínech, čas se zákazníkovi podrží, zpráva odejde a termín čeká, až zákazník odpoví. Bez schválení zákazníkovi nic neodejde a čas nikdo nedrží. '
        .'Volej jen tehdy, když řemeslník v téhle zprávě výslovně řekne, ať se zákazníka zeptáš nebo mu čas nabídneš. Když je to s ním už domluvené, volej record_agreed_appointment. Když z jeho slov nepoznáš, jestli je to domluvené, nebo se má zákazník zeptat, nevolej nic a zeptej se: „Máš to s ním domluvené, nebo se ho mám zeptat?“ '
        .'Zakázku najdi přes search_records nebo get_record; když člověk nebo zakázka v šuplíku nejsou, nic nezakládej a řekni mu to. '
        .'kind a parts pošli stejně jako u record_agreed_appointment (den bez času je pracovní doba toho dne, zaměření bez konce doplní nastavení, u práce bez konce se zeptej „Do kdy to mám blokovat?“). '
        .'text je zpráva zákazníkovi, odejde pod jeho jménem jako jeho vlastní: piš jeho slovy v 1. osobě, krátce a slušně, a zeptej se, jestli se mu čas hodí. Místo dne a hodiny dej do textu {time:1}, kód tam doplní celý čas i s předložkou („ve středu 25. listopadu v 9:00“). Den, datum, hodinu ani předložku před {time:1} sama nepiš, jinak by byl čas ve zprávě dvakrát; napiš třeba „Dobrý den, mohl bych přijet {time:1} na zaměření. Hodí se vám to?“ Nic, co neřekl, nepřidávej. Do claims dej jeho zprávy, o které se zpráva opírá; před kartou se zpráva porovná s jeho slovy. '
        .'Když výsledek řekne, že zákazníkovi nemáš kam napsat, nic nevzniklo: řekni mu to a nabídni, že termín zapíšeš jako domluvený, až se se zákazníkem domluví sám. Když je čas obsazený domluveným termínem, řekni mu s čím a podle get_free_time mu nabídni volno. Když čas drží čekající termín jiného zákazníka, řekni mu čí a zeptej se, co s ním; tomu zákazníkovi nic nepiš.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať se zákazníka zeptáš nebo mu čas nabídneš, doslova z jeho zprávy, jak ji napsal; ne jen čas. Nic nepřidávej.';

    private const string TEXT_DESCRIPTION = 'Zpráva pro zákazníka s {time:1} místo dne a hodiny; den, datum ani hodinu jinde v textu nepiš. Odejde přesně takhle, jako zpráva řemeslníka.';

    public const string NOT_RAISED = 'Karta nevznikla, zákazníkovi nic neodešlo. ';

    public const string READY = 'Karta je u něj. Zákazníkovi nic neodešlo a čas zatím nikdo nedrží: až kartu schválí, čas se zákazníkovi podrží a zpráva odejde. Řekni mu jednou větou, že to má ke schválení.';

    private const string FAILED = 'Kartu se nepodařilo založit';

    public const string NO_KIND = self::NOT_RAISED.'Pošli kind a parts; když z věty nepoznáš druh, zeptej se „Zaměření, nebo práce?“';

    public const string UNREACHABLE = self::NOT_RAISED.'Tomuhle zákazníkovi teď nemáš kam napsat, takže se ho zeptat nejde. Řekni to řemeslníkovi a nabídni mu, že termín zapíšeš jako domluvený (record_agreed_appointment), až se se zákazníkem domluví sám.';

    public const string TIME_TAKEN = self::NOT_RAISED.'V tom čase už má domluvený jiný termín. Řekni mu to a podle get_free_time mu nabídni volno.';

    /** Srážka s čekajícím termínem jiného zákazníka: zakladatel 4. 12. 2026 k #1598 „Odmítnout a zeptat (Doporučeno)“. */
    public const string COLLIDES = self::NOT_RAISED.'Ten čas drží termín, který čeká na potvrzení: %s. Řekni mu, čí je, a zeptej se, co s ním; tomu zákazníkovi nic nepiš.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    /** Věta karty: komu, jaký čas se podrží a znění zprávy; ženský, mužský tvar. */
    public const array CARD = ['Komu: %1$s. Podržím termín %2$s a napsala bych takhle: „%3$s“ Můžu to poslat?', 'Komu: %1$s. Podržím termín %2$s a napsal bych takhle: „%3$s“ Můžu to poslat?'];

    /** Zákazník bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private Proposals $proposals, private AppointmentKinds $kinds, private ClaimKinds $claims, private HisWordsInTurn $words, private CardByAgreement $agreement) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $time = ['type' => ['string', 'null'], 'description' => 'HH:MM, nebo null.'];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'job_id' => ['type' => 'string', 'description' => 'ID zakázky (z search_records nebo get_record).'],
                'kind' => ['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu.'],
                'parts' => ['type' => 'array', 'description' => 'Dny termínu. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.', 'items' => [
                    'type' => 'object',
                    'properties' => ['date' => ['type' => 'string', 'description' => 'Den RRRR-MM-DD.'], 'from_time' => $time, 'to_time' => $time],
                    'required' => ['date', 'from_time', 'to_time'],
                    'additionalProperties' => false,
                ]],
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
            return $this->waiting($call, $run, $raised);
        }
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NOT_RAISED.ucfirst(JobPerson::NOT_FOUND));
        }
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }
        $card = CompanyContext::run($run->turn->companyId, fn (): array|string => $this->card($call, $run, $jobId));
        if (is_string($card)) {
            return ToolOutcome::error($card);
        }
        [$deferral, $message] = $card;

        // Kontrola proti jeho slovům až nad kartou, která může vzniknout: obsazený čas ani nedosažitelný zákazník volání modelu nestojí.
        // Z kontejneru až při volání: registr rozhodnutí brány, který kontrola čte, závisí na nástrojích.
        return app(DictationCheck::class)->refusal($call, $run, $message)
            ?? $this->raised($call, $run, $this->proposals->raise($run->actor(), $run->approval($call, $deferral)));
    }

    /**
     * Karta s řetězem podržení a zprávy a znění zprávy s časem, nebo instruktivní chyba; čte v kontextu firmy tahu.
     *
     * @return array{Deferral, string}|string
     */
    private function card(ToolCall $call, ToolRun $run, string $jobId): array|string
    {
        $kind = AppointmentKind::tryFrom(is_string($call->input['kind'] ?? null) ? $call->input['kind'] : '');
        if ($kind === null) {
            return self::NO_KIND;
        }
        $worker = TradesmanCalendar::worker($run);
        $timezone = TradesmanCalendar::timezone($run);
        $during = app(AgreedParts::class)->of($kind, $call->input['parts'] ?? null, $worker, $timezone);
        if (is_string($during)) {
            return self::NOT_RAISED.$during;
        }
        $customer = Person::query()->find(JobCustomer::of($jobId));
        $room = app(ReachableRoom::class)->of($customer?->id);
        if ($customer === null || $room === null) {
            return self::UNREACHABLE;
        }
        try {
            HoldForCustomerCommand::ensureFree($worker, $during);
        } catch (Rejection $rejection) {
            return $this->refused($run, $rejection->reasonCode, $rejection->data);
        }
        $draft = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $text = OfferedTimeText::card($draft, $during[0]->start, $timezone, $violation);
        if ($text === null) {
            return (string) $violation;
        }
        $hold = HoldForCustomerCommand::input($jobId, $worker, $kind, array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $during));
        $message = OfferedTimeMessageCommand::input($jobId, IsoTimeRange::instantIn($during[0]->start, $timezone), $draft, $text);

        return [new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($run, $customer, SpokenTime::on($during[0]->start, $timezone), $text),
            new CommandCall(ChainCommand::NAME, ['steps' => [
                ['type' => HoldForCustomerCommand::NAME, 'input' => $hold],
                ['type' => OfferedTimeMessageCommand::NAME, 'input' => $message],
            ]]),
        ), $text];
    }

    /** Výsledek založení karty; čas, který mezitím někdo zabral, řekne po pravdě. */
    private function raised(ToolCall $call, ToolRun $run, Result $raised): ToolOutcome
    {
        $code = $raised->rejectionCode('');

        return in_array($code, ['time_taken', 'collides_with_hold'], true)
            ? ToolOutcome::fromAction($raised, $this->refused($run, $code, $raised->data))
            : $this->waiting($call, $run, $raised);
    }

    /** Karta čeká na něj, nebo ji hned schválí dohoda o termínech, která podržení pro tohoto zákazníka povolí. */
    private function waiting(ToolCall $call, ToolRun $run, Result $raised): ToolOutcome
    {
        return $this->agreement->outcome($run, $raised, HoldAppointment::class, $this->person($call, $run->turn), self::READY, self::FAILED);
    }

    /**
     * Proč karta nevznikla, když čas drží jiný termín; srážka s čekajícím termínem řekne, čí je.
     *
     * @param  array<string, mixed>  $data
     */
    private function refused(ToolRun $run, string $code, array $data): string
    {
        return $code === 'time_taken' ? self::TIME_TAKEN
            : sprintf(self::COLLIDES, RecordAgreedAppointmentTool::holder($run->turn->companyId, $data['collides_with_appointment_id'] ?? null));
    }

    /**
     * Věta karty s celým jménem, časem a zněním zprávy: mobil zatím ukáže jen ji (TODO(#1600)).
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     */
    private function sentence(ToolRun $run, Person $customer, string $time, string $text): string
    {
        $gender = app(AssistantPersonas::class)->of($run->turn->companyId)->gender;

        return sprintf($gender->pick(...self::CARD), $customer->shownName() ?? self::UNNAMED, $time, $text);
    }
}
