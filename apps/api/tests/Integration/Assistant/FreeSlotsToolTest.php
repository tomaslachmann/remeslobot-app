<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Travel\HomeTravel;
use App\Domain\Appointments\Travel\TravelCoverage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeSlots\HomeTravelFact;
use App\Domain\Assistant\Tools\FreeSlots\TravelDestination;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Company\Company;
use App\Domain\Rooms\Room;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Rooms;

/*
 * Čtecí nástroj `list_free_slots` (#435): volná okna řemeslníka za období, na které se zákazník ptá.
 * Zákazník z výsledku nepozná nic o ostatních zákaznících a zakázkách, neznámé není volné, řemeslník
 * i zákazník jsou z tahu a čte se pod RLS firmy. „Teď“ je pondělí 9. 11. 2026 10:00, nejdřívější začátek
 * úterý 10. 11. 0:00 (úterý se do 18:00 ještě stihne ověřit), pracovní doba Po–Pá 8–16, zaměření hodina.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** Tah zákazníka v místnosti `$room`, ve kterém model zavolá `list_free_slots`; vrátí výstup volání. */
function freeSlots(Company $company, string $room, array $input, AssistantMode $mode = AssistantMode::Customer): ToolOutcome
{
    // Tah odpovídá jen na novou zprávu: výstup z dřívějšího tahu nesmí projít jako výsledek.
    RecordingDecision::forget();
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, $input, id: 'call_slots'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room, $mode);

    return RecordingDecision::output('call_slots');
}

function freeSlotsRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
}

/** Tělo výsledku z obalu se zdrojem. */
function freeSlotsBody(ToolOutcome $outcome): array
{
    $result = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR);

    expect($outcome->isError)->toBeFalse()->and($result['source'])->toBe(FreeSlotsTool::NAME);

    // `id` okna nese čas a podpis firmy (#711), porovnává ho `FreeWindowClaimTest`.
    $result['body']['windows'] = array_map(fn (array $window) => array_diff_key($window, ['id' => true]), $result['body']['windows']);

    return $result['body'];
}

function freeWindow(string $from, string $to): array
{
    return ['starts_at' => "{$from}:00+01:00", 'ends_at' => "{$to}:00+01:00"];
}

/** Výsledek bez mluvené podoby (`spoken`, `spoken_*` a znění slovy ve větě). */
function freeSlotsUnspoken(array $body): array
{
    return array_map(fn (mixed $value) => match (true) {
        is_array($value) => freeSlotsUnspoken($value),
        is_string($value) => preg_replace('/ \(slovy: [^)]+\)/u', '', $value),
        default => $value,
    }, array_filter($body, fn (int|string $key) => ! str_starts_with((string) $key, 'spoken'), ARRAY_FILTER_USE_KEY));
}

it('v hovoru řekne slovy i dny, které se už nestihnou ověřit', function (string $from, string $days) {
    $scene = Appointments::scene();
    PhoneTestMode::register();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => $from, 'to' => '2026-11-10'], AssistantMode::Phone));

    expect($body['too_late'])->toStartWith($days);
})->with([
    'jeden den' => ['2026-11-09', 'Den 2026-11-09 (slovy: v pondělí devátého listopadu) se už nestihne ověřit'],
    'víc dní' => ['2026-11-08', 'Dny 2026-11-08 (slovy: v neděli osmého listopadu)–2026-11-09 (slovy: v pondělí devátého listopadu) se už nestihnou ověřit'],
]);

it('v hovoru přidá k časům v kalendáři slova pro hlas i pro kontrolu věty', function () {
    $scene = Appointments::scene();
    PhoneTestMode::register();
    $input = ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-11'];

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), $input, AssistantMode::Phone));

    expect($body['spoken_from'])->toBe('v úterý desátého listopadu')
        ->and($body['spoken_to'])->toBe('ve středu jedenáctého listopadu')
        ->and($body['spoken_earliest_start'])->toBe('v úterý desátého listopadu')
        ->and($body['windows'][0])->toBe([
            ...freeWindow('2026-11-10T08:00', '2026-11-10T16:00'),
            'spoken' => 'v úterý desátého listopadu od osmi hodin do šestnácti hodin',
        ]);
});

it('vrátí okna období v pásmu firmy, až od nejdřívějšího začátku a bez dní mimo pracovní dobu; hovor k nim jen přidá slova', function (AssistantMode $mode, Closure $setUp, Closure $machine) {
    $scene = Appointments::scene();
    $setUp();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-09', 'to' => '2026-11-15'], $mode));

    expect($machine($body))->toBe([
        'from' => '2026-11-09',
        'to' => '2026-11-15',
        'earliest_start' => '2026-11-10T00:00:00+01:00',
        'too_late' => 'Den 2026-11-09 se už nestihne ověřit: čas v něm nabídnout ani podržet nejde a o volnu v něm výsledek nic neříká. Okna jsou jen ze dnů od earliest_start.',
        'minutes' => 60,
        'travel' => FreeSlotsTool::travel(TravelCoverage::NoNeighbours, TravelDestination::NO_ADDRESS),
        'home_travel' => HomeTravelFact::of(HomeTravel::NoHomeBase),
        'windows' => [
            freeWindow('2026-11-10T08:00', '2026-11-10T16:00'),
            freeWindow('2026-11-11T08:00', '2026-11-11T16:00'),
            freeWindow('2026-11-12T08:00', '2026-11-12T16:00'),
            freeWindow('2026-11-13T08:00', '2026-11-13T16:00'),
        ],
    ]);
})->with([
    'psaný rozhovor beze změny' => [AssistantMode::Customer, fn () => null, fn (array $body) => $body],
    'hovor bez slov' => [AssistantMode::Phone, fn () => PhoneTestMode::register(), fn (array $body) => freeSlotsUnspoken($body)],
]);

it('termíny, obsazení a nepřítomnost okna děraví, ale z výsledku není poznat nic o zákaznících a zakázkách', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $agreed = $other->agreed(Appointments::slot('2026-11-11 09:00'));
    // Čekající termín jiného zákazníka: zákazníkovi se čas, který se s ním kryje, nenabízí.
    $held = $other->held($other->assistant(), Appointments::slot('2026-11-11 13:00'));
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 08:00+01,2026-11-12 10:00+01)']);
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-13,2026-11-14)']);

    $outcome = freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-13']);

    expect(freeSlotsBody($outcome)['windows'])->toBe([
        freeWindow('2026-11-11T08:00', '2026-11-11T09:00'),
        freeWindow('2026-11-11T10:00', '2026-11-11T13:00'),
        freeWindow('2026-11-11T14:00', '2026-11-11T16:00'),
        freeWindow('2026-11-12T10:00', '2026-11-12T16:00'),
    ])->and(array_keys(freeSlotsBody($outcome)))->toEqualCanonicalizing(['from', 'to', 'earliest_start', 'minutes', 'travel', 'home_travel', 'windows'])
        // Zakázka zákazníka nemá adresu: okna jsou jen podle kalendáře a Bára ví proč.
        ->and(freeSlotsBody($outcome)['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoDestination, TravelDestination::NO_ADDRESS))
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);

    foreach ([$agreed, $held, $other->jobId, $other->customerId, $scene->jobId, $scene->customerId, $scene->workerId, 'Koupelna', '602111222'] as $secret) {
        expect($outcome->text)->not->toContain($secret);
    }
});

it('okno, do kterého se zaměření nevejde, vypadne; práce délku neurčuje, tak v ní zůstane', function (string $kind, array $windows, ?int $minutes) {
    $scene = Appointments::scene();
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 08:00+01,2026-11-11 15:30+01)']);

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => $kind, 'from' => '2026-11-11', 'to' => '2026-11-11']));

    expect($body['windows'])->toBe($windows)
        ->and($body['minutes'])->toBe($minutes);
})->with([
    'zaměření' => ['survey', [], 60],
    'práce' => ['work', [['starts_at' => '2026-11-11T15:30:00+01:00', 'ends_at' => '2026-11-11T16:00:00+01:00']], null],
]);

it('čas vybraný z okna jde podržet: okna jsou užší než to, co pustí kontrola podržení', function () {
    $scene = Appointments::scene();
    $scene->otherCustomer()->agreed(Appointments::slot('2026-11-10 13:00'));

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']));
    $start = IsoTimeRange::fromFields($body['windows'][0])?->start;

    expect($scene->hold($scene->assistant(), new TimeRange($start, $start->addMinutes($body['minutes'])))->ok())->toBeTrue();
});

it('období celé před nejdřívějším začátkem nebo v minulosti dá prázdná okna a řekne, odkud nabízet jde', function (array $input) {
    $scene = Appointments::scene();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', ...$input]));

    expect($body['windows'])->toBe([])
        ->and($body['earliest_start'])->toBe('2026-11-10T00:00:00+01:00')
        ->and($body['too_late'])->toBe($input['from'] === $input['to'] ? "Den {$input['from']} se už nestihne ověřit: čas v něm nabídnout ani podržet nejde a o volnu v něm výsledek nic neříká." : "Dny {$input['from']}–{$input['to']} se už nestihnou ověřit: čas v nich nabídnout ani podržet nejde a o volnu v nich výsledek nic neříká.");
})->with([
    'dnešek' => [['from' => '2026-11-09', 'to' => '2026-11-09']],
    'minulý týden' => [['from' => '2026-11-02', 'to' => '2026-11-06']],
    'rok, který tabulka svátků nepokrývá' => [['from' => '2025-12-01', 'to' => '2025-12-05']],
    'počátek letopočtu' => [['from' => '0001-01-01', 'to' => '0001-01-05']],
]);

it('období přes nejdřívější začátek se čte až od něj', function () {
    $scene = Appointments::scene();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-02', 'to' => '2026-11-10']));

    expect($body['windows'])->toBe([freeWindow('2026-11-10T08:00', '2026-11-10T16:00')])
        ->and($body['too_late'])->toBe('Dny 2026-11-02–2026-11-09 se už nestihnou ověřit: čas v nich nabídnout ani podržet nejde a o volnu v nich výsledek nic neříká. Okna jsou jen ze dnů od earliest_start.');
});

it('období celé za nejdřívějším začátkem o dnech, které se nestihnou ověřit, nic neříká', function () {
    $scene = Appointments::scene();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11']));

    expect($body)->not->toHaveKey('too_late')
        ->and($body['windows'])->toBe([freeWindow('2026-11-11T08:00', '2026-11-11T16:00')]);
});

it('po 16:00 je zítřek celý pozdě: výsledek to řekne, místo aby tvrdil, že řemeslník nemá volno (živá zkouška čt 19:43)', function () {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at('2026-11-09 16:00'));

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']));

    expect($body['windows'])->toBe([])
        ->and($body['earliest_start'])->toBe('2026-11-11T00:00:00+01:00')
        ->and($body['too_late'])->toBe('Den 2026-11-10 se už nestihne ověřit: čas v něm nabídnout ani podržet nejde a o volnu v něm výsledek nic neříká.')
        ->and($body['travel'])->toStartWith('Ve dnech období od earliest_start nemá řemeslník žádné volné okno');
});

it('tak daleko dopředu se kalendář nečte: chyba pro model, tah nespadne', function (string $from, string $to) {
    $scene = Appointments::scene();

    $outcome = freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => $from, 'to' => $to]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(FreeSlotsTool::TOO_FAR);
})->with([
    'rok 2040' => ['2040-01-02', '2040-01-05'],
    'poslední den kalendáře' => ['9999-12-31', '9999-12-31'],
    'den po roce od dneška' => ['2027-11-10', '2027-11-10'],
    'konec období přes rok od dneška' => ['2027-11-09', '2027-11-10'],
]);

it('rok od dneška v pásmu firmy se ještě čte', function () {
    $scene = Appointments::scene();
    // V Praze je už úterý 10. 11. 2026, v UTC ještě pondělí: strop se počítá od dne firmy.
    $this->travelTo(Appointments::at('2026-11-10 00:30'));

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2027-11-10', 'to' => '2027-11-10']));

    expect($body['windows'])->toBe([freeWindow('2027-11-10T08:00', '2027-11-10T16:00')]);
});

it('neznámé není volné: bez napojeného obsazení a nepřítomností žádné okno', function () {
    $scene = Appointments::scene();
    $room = freeSlotsRoom($scene);
    app()->offsetUnset(BusyTimeSource::class);
    app()->offsetUnset(AbsenceSource::class);

    $outcome = freeSlots($scene->company, $room, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(FreeSlotsTool::CALENDAR_UNKNOWN);
});

it('firma bez pracovní doby žádné okno nedá', function () {
    $company = Companies::create('Hájek podlahy');
    Companies::addMember($company, Companies::user());
    $room = (string) Rooms::sms($company, '+420777123456', 'Dobrý den.')->roomId;

    $outcome = freeSlots($company, $room, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(FreeSlotsTool::CALENDAR_UNKNOWN);
});

it('místnost bez člověka volno nedostane, stejně jako ve scénáři firmy', function () {
    $scene = Appointments::scene();
    $room = (string) Rooms::sms($scene->company, null, 'Kdy máte čas?')->roomId;

    $outcome = freeSlots($scene->company, $room, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(FreeSlotsTool::NO_CUSTOMER);
});

it('ve firmě s víc členy parťák nehádá, čí volno říct', function () {
    $scene = Appointments::scene();
    Companies::addMember($scene->company, Companies::user());

    $outcome = freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(FreeSlotsTool::NO_WORKER);
});

it('neplatné období je instruktivní chyba pro model', function (array $input, string $text) {
    $scene = Appointments::scene();

    $outcome = freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', ...$input]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe($text);
})->with([
    'víc než 31 dní' => [['from' => '2026-11-09', 'to' => '2026-12-10'], InputDays::INVALID_RANGE],
    'obrácené' => [['from' => '2026-11-12', 'to' => '2026-11-10'], InputDays::INVALID_RANGE],
    'den mimo kalendář' => [['from' => '2026-11-31', 'to' => '2026-12-01'], InputDays::INVALID_DATE],
]);

it('období na hraně 31 dní se ještě čte', function () {
    $scene = Appointments::scene();

    $body = freeSlotsBody(freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'survey', 'from' => '2026-11-09', 'to' => '2026-12-09']));

    expect($body['to'])->toBe('2026-12-09')
        ->and($body['windows'])->not->toBe([]);
});

it('neznámý druh termínu odmítne brána podle schématu', function () {
    $scene = Appointments::scene();

    $outcome = freeSlots($scene->company, freeSlotsRoom($scene), ['kind' => 'repair', 'from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith(ToolInputStep::INVALID_INPUT);
});

it('neznámý druh, který projde mimo bránu, dostane radu s druhy z registru', function () {
    $turn = new AssistantTurn((string) Str::uuid7(), (string) Str::uuid7(), AssistantMode::Customer, RoomTurnSubject::NAME, (string) Str::uuid7(), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_slots', FreeSlotsTool::NAME, '{"kind":"repair","from":"2026-11-10","to":"2026-11-10"}');

    $outcome = app(FreeSlotsTool::class)->run($call, new ToolRun($turn, 'key', Actor::assistant($turn->companyId)));

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe('Takový druh termínu neznáš. Pošli jeden z: survey, work.');
});

it('argumenty navíc řemeslníka, zákazníka ani místnost nezmění: kalendář jiné firmy se nečte', function () {
    $scene = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák podlahy'), '602333444');
    $b->agreed(Appointments::slot('2026-11-11 09:00'));
    $input = ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11'];
    foreach ([$b->company->id, $b->workerId, $b->customerId, freeSlotsRoom($b)] as $planted) {
        BlindFake::knows($planted, 'id jiné firmy je záměrně podstrčený argument navíc, test hlídá, že se nečte');
    }

    $foreign = freeSlots($scene->company, freeSlotsRoom($scene), [...$input, 'company_id' => $b->company->id, 'worker_user_id' => $b->workerId, 'customer_id' => $b->customerId, 'room_id' => freeSlotsRoom($b)]);

    expect(freeSlotsBody($foreign)['windows'])->toBe([freeWindow('2026-11-11T08:00', '2026-11-11T16:00')])
        // Druhá firma svůj termín v kalendáři vidí.
        ->and(freeSlotsBody(freeSlots($b->company, freeSlotsRoom($b), $input))['windows'])->toBe([
            freeWindow('2026-11-11T08:00', '2026-11-11T09:00'),
            freeWindow('2026-11-11T10:00', '2026-11-11T16:00'),
        ]);
});

it('člen dvou firem: termín v jiné firmě okna této firmy nezmění (RLS)', function () {
    $worker = Companies::user();
    $firm = function (string $name, string $phone) use ($worker): Appointments {
        $company = Companies::create($name);
        Companies::addMember($company, $worker);
        $hours = [['08:00', '16:00']];
        CompanyActions::run($company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
        $customer = (string) Rooms::sms($company, $phone, 'Dobrý den.')->senderPersonId;

        return new Appointments($company, $worker->id, $customer, Jobs::create($company, $customer));
    };
    $a = $firm('Hájek podlahy', '+420777123456');
    $firm('Novák podlahy', '+420602333444')->agreed(Appointments::slot('2026-11-11 09:00'));

    $body = freeSlotsBody(freeSlots($a->company, freeSlotsRoom($a), ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11']));

    expect($body['windows'])->toBe([freeWindow('2026-11-11T08:00', '2026-11-11T16:00')]);
});
