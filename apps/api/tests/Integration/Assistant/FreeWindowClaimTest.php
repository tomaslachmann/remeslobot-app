<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CreateAppointment\HoldTexts;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\ToolTimes\WrittenToolTimes;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Tvrzení `free_window` přes šev tahu s fake modelem (#711): Bára zákazníkovi řekne okno z `list_free_slots`
 * nebo čas v něm, čas skládá kód, jinde než z výsledku `list_free_slots` se nevezme. Zakladatel 5. 12. 2026
 * (#1789): „Rovnou, bez karty (Doporučeno)“: odpověď jen s volnými časy z kalendáře odejde hned, bez karty
 * a bez oznámení; cena vedle ní a „mluvím jen já“ ji pošlou na kartu. „Teď“ je pondělí 9. 11. 2026
 * 10:00, pracovní doba Po–Pá 8–16, zaměření hodina (`Appointments`).
 */

uses(CleanDatabase::class);

const FREE_WINDOW_TIME = '2026-11-11T10:00:00+01:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    PriceList::acceptSignatures();
    GrantedAreas::install(false);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(function () {
    Turns::repairInserts();
});

/**
 * Tah: Bára se podívá přes `list_free_slots` na středu a čtvrtek a odpoví, `$claims` dostane okna z výsledku.
 *
 * @param  Closure(list<array<string, string>>): list<array<string, mixed>>  $claims
 * @param  list<Reply>  $then  co model odpoví po odpovědi
 */
function freeWindowModel(string $kind, string $text, Closure $claims, array $then): FakeModel
{
    return FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => $kind, 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        fn () => ReplyTurns::call($text, $claims(json_decode(RecordingDecision::output('call_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'])),
        ...$then,
    ]);
}

/** `id` okna s posunutým časem; podpis zůstane starý. */
function freeWindowShifted(string $id, int $seconds): string
{
    $parts = explode(':', $id);
    $parts[1] = (string) ((int) $parts[1] + $seconds);
    $parts[2] = (string) ((int) $parts[2] + $seconds);

    return implode(':', $parts);
}

/** @return list<object> karty schválení firmy */
function freeWindowCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<object> oznámení řemeslníkovi */
function freeWindowNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->get()->all());
}

/**
 * Odpověď s volným časem a cenou z potvrzeného ceníku: cena ji pošle na kartu (#1789).
 *
 * @return Closure(list<array<string, string>>): list<array<string, mixed>>
 */
function freeWindowWithPrice(Appointments $scene): Closure
{
    $item = PriceList::confirmedItem($scene->company, actor: $scene->tradesman());

    return fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [FREE_WINDOW_TIME]], ['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]];
}

const FREE_WINDOW_WITH_PRICE = 'Můžu ve středu 11. listopadu v 10:00, pokládka vyjde 4–5 tisíc.';

it('čas z list_free_slots odejde bez povolení hned: žádná karta, žádné oznámení, čas složí kód a kontrola vidí jen jeho oporu (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $model = freeWindowModel('survey', 'Můžu vám nabídnout {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [FREE_WINDOW_TIME]]], [ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);
    $checked = ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0];

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute')->not->toContain('gate_decision:propose', 'gate_decision:execute_and_notify')
        ->and($model->remaining())->toBe(1)
        ->and($checked)->toMatchArray(['kind' => 'free_window', 'times' => [['starts_at' => FREE_WINDOW_TIME, 'ends_at' => '2026-11-11T11:00:00+01:00']], 'phrase' => 've středu 11. listopadu v 10:00'])
        ->and(array_keys($checked))->toEqualCanonicalizing(['kind', 'id', 'times', 'phrase'])
        ->and(GrantedAreas::$asked)->not->toContain(FreeWindowClaim::class)
        ->and(freeWindowCards($scene->company))->toBe([])
        ->and(freeWindowNotices($scene->company))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu vám nabídnout ve středu 11. listopadu v 10:00.']);
});

it('volný čas vedle ceny jde bez povolení na kartu a zákazník dostane „ověřím a ozvu se“ (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}, pokládka vyjde {claim:2}.', freeWindowWithPrice($scene), [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $payload = json_decode(freeWindowCards($scene->company)[0]->payload, true);

    expect(Turns::steps($scene->company))->toContain('gate_decision:propose')
        ->and($payload['command']['input']['reply']['text'])->toBe(FREE_WINDOW_WITH_PRICE)
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class)->not->toContain(FreeWindowClaim::class)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
});

it('zákazník v režimu „mluvím jen já“: volný čas jde na kartu, sám neodejde (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    Outbound::silent($scene->company, (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::of($room)));
    freeWindowModel('survey', 'Můžu {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [FREE_WINDOW_TIME]]], [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $payload = json_decode(freeWindowCards($scene->company)[0]->payload, true);

    expect(Turns::steps($scene->company))->toContain('gate_decision:propose')
        ->and($payload['command']['input']['reply']['text'])->toBe('Můžu ve středu 11. listopadu v 10:00.')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('okno pro práci řekne Bára celé, čas v něm jen od začátku a bez délky', function (?string $start, string $phrase) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('work', 'Mám volno {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[1]['id'], 'starts_at' => array_filter([$start])]], [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(["Mám volno {$phrase}."]);
})->with([
    'celé okno' => [null, 've čtvrtek 12. listopadu od 8:00 do 16:00'],
    'čas v okně' => ['2026-11-12T13:00:00+01:00', 've čtvrtek 12. listopadu ve 13:00'],
]);

// #1668: id okna může být z paměti nástrojů a mezitím zastarat; tah nekončí, Bára dostane radu se jménem čtecího nástroje.
it('vymyšlené, cizí ani obsazené okno neodejde ani s povolením: rada podívat se přes list_free_slots, tah pokračuje', function (Closure $claim, string $advice) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $model = freeWindowModel('survey', 'Můžu {claim:1}.', fn (array $windows) => [['kind' => 'free_window', ...$claim($windows, $scene)]], [ReplyTurns::call('Který jiný den by se vám hodil?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[1][0])->toContain($advice)
        ->and(freeWindowCards($scene->company))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Který jiný den by se vám hodil?']);
})->with([
    'vymyšlené id' => [fn () => ['window_id' => 'window:1:2:60:'.str_repeat('a', 64), 'starts_at' => []], FreeWindowClaim::UNKNOWN],
    'id posunuté na jiný volný den' => [fn (array $windows) => ['window_id' => freeWindowShifted($windows[0]['id'], 86400), 'starts_at' => []], FreeWindowClaim::UNKNOWN],
    'id s jinou délkou času' => [fn (array $windows) => ['window_id' => preg_replace('/:60:/', ':5:', $windows[0]['id'], 1), 'starts_at' => ['2026-11-11T15:55:00+01:00']], FreeWindowClaim::UNKNOWN],
    'okno jiného řemeslníka téže firmy' => [fn (array $windows, Appointments $scene) => ['window_id' => new FreeWindow($scene->company->id, '0190a0a0-0000-7000-8000-000000000001', AppointmentKind::Survey, new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00')), 60)->id, 'starts_at' => []], FreeWindowClaim::UNKNOWN],
    // Stejný řemeslník a stejný čas, jen id z výsledku jiné firmy.
    'okno jiné firmy' => [fn (array $windows, Appointments $scene) => ['window_id' => new FreeWindow('0190a0a0-0000-7000-8000-000000000000', $scene->workerId, AppointmentKind::Survey, new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00')), 60)->id, 'starts_at' => []], FreeWindowClaim::UNKNOWN],
    'okno se mezitím obsadilo' => [function (array $windows, Appointments $scene) {
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 09:30+01,2026-11-11 11:00+01)']);

        return ['window_id' => $windows[0]['id'], 'starts_at' => []];
    }, FreeWindowClaim::TAKEN],
    'okno mezitím podržel jiný zákazník' => [function (array $windows, Appointments $scene) {
        $other = $scene->otherCustomer();
        $other->held($other->customer(), Appointments::slot('2026-11-11 10:00', 60));

        return ['window_id' => $windows[0]['id'], 'starts_at' => []];
    }, FreeWindowClaim::TAKEN],
    'čas v okně se mezitím obsadil' => [function (array $windows, Appointments $scene) {
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 10:30+01,2026-11-11 11:00+01)']);

        return ['window_id' => $windows[0]['id'], 'starts_at' => [FREE_WINDOW_TIME]];
    }, FreeWindowClaim::TAKEN],
]);

it('čas, který se do platného okna nevejde nebo je napsaný jinak: Bára dostane další pokus s radou podle důvodu', function (string $start, string $advice, string $notAdvice) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $model = freeWindowModel('survey', 'Můžu {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [$start]]], [
        fn () => ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'free_window', 'window_id' => json_decode(RecordingDecision::output('call_slots')->text, true)['body']['windows'][0]['id'], 'starts_at' => [FREE_WINDOW_TIME]]], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[1][0])->toContain($advice)->not->toContain($notAdvice)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu ve středu 11. listopadu v 10:00.']);
})->with([
    'před začátkem okna' => ['2026-11-11T07:30:00+01:00', 'nevejde', 'ISO'],
    'v jiném dni' => ['2026-11-13T10:00:00+01:00', 'nevejde', 'ISO'],
    'o minutu moc pozdě, jen 59 minut do konce' => ['2026-11-11T15:01:00+01:00', 'nevejde', 'ISO'],
    'slovy místo ISO' => ['ve středu v deset', 'ISO 8601 s posunem', 'nevejde'],
]);

it('čas, který Bára tomuhle zákazníkovi právě podržela: dostane další pokus a řekne, že to ověří (#812)', function (?string $startsAt) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $held = new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00'));
    $window = fn (): string => json_decode(RecordingDecision::output('call_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0]['id'];
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'work', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        HoldTurns::call(HoldTurns::input($held, $scene->jobId, kind: 'work')),
        fn () => ReplyTurns::call('Mám volno {claim:1}.', [['kind' => 'free_window', 'window_id' => $window(), 'starts_at' => array_filter([$startsAt])]], 'call_first'),
        ReplyTurns::call('Termín jsem pro vás podržela a ověřím ho u řemeslníka.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[2][0])->toStartWith('Tenhle termín ještě čeká')
        ->and(ReplyTurns::results($model)[2][1])->toBeTrue()
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Termín jsem pro vás podržela a ověřím ho u řemeslníka.']);
})->with([
    'celé okno' => [null],
    'čas v okně' => [FREE_WINDOW_TIME],
]);

it('okno, ze kterého je už domluvený termín tohoto zákazníka: Bára ho řekne jako jeho termín (#812)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true);
    $held = new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00'));
    $appointment = fn (): string => HoldTurns::appointments($scene)[0]->id;
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'work', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        HoldTurns::call(HoldTurns::input($held, $scene->jobId, kind: 'work')),
        fn () => ReplyTurns::call('Mám volno {claim:1}.', [['kind' => 'free_window', 'window_id' => json_decode(RecordingDecision::output('call_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0]['id'], 'starts_at' => []]], 'call_first'),
        fn () => ReplyTurns::call('Počítáme s vámi {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $appointment()]], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[2][0])->toContain($appointment())
        ->and(ReplyTurns::results($model)[2][1])->toBeTrue()
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Počítáme s vámi ve středu 11. listopadu v 8:00.']);
});

it('víc hodin jednoho dne: den zazní jednou, po sobě (#812)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => ['2026-11-11T13:00:00+01:00', '2026-11-11T08:00:00+01:00', FREE_WINDOW_TIME, FREE_WINDOW_TIME]]], [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu ve středu 11. listopadu v 8:00, v 10:00 nebo ve 13:00.']);
});

it('jeden z víc časů neplatí: neodejde žádný', function (Closure $change, array $starts, string $advice) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $model = freeWindowModel('survey', 'Můžu {claim:1}.', function (array $windows) use ($change, $scene, $starts) {
        $change($scene);

        return [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => $starts]];
    }, [ReplyTurns::call('Na který čas se mám podívat?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[1][0])->toContain($advice)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Na který čas se mám podívat?']);
})->with([
    'druhý se do okna nevejde' => [fn () => null, [FREE_WINDOW_TIME, '2026-11-11T15:30:00+01:00'], 'nevejde'],
    'druhý napsaný slovy' => [fn () => null, [FREE_WINDOW_TIME, 've středu v deset'], 'ISO 8601'],
    'druhý se mezitím obsadil' => [fn (Appointments $scene) => $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 13:00+01,2026-11-11 14:00+01)']), [FREE_WINDOW_TIME, '2026-11-11T13:00:00+01:00'], 'už volný není'],
]);

it('karta založená před seznamem časů: null je celé okno a jeden řetězec jeden čas (#812)', function (?string $startsAt, string $from, string $to, string $phrase) {
    $scene = Appointments::scene();
    $window = new FreeWindow($scene->company->id, $scene->workerId, AppointmentKind::Survey, new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00')), 60);
    $claim = ['kind' => 'free_window', 'window_id' => $window->id, 'starts_at' => $startsAt];
    $script = new ScriptContent([], [], [], [], []);
    $kind = new FreeWindowClaim;

    [$support, $spoken] = CompanyContext::run($scene->company->id, fn () => [$kind->support($claim, $script), $kind->phrase($claim, $script)]);

    expect($support)->toBe(['id' => $window->id, 'times' => [['starts_at' => $from, 'ends_at' => $to]]])
        ->and($spoken)->toBe($phrase);
})->with([
    'null' => [null, '2026-11-11T08:00:00+01:00', '2026-11-11T16:00:00+01:00', 've středu 11. listopadu od 8:00 do 16:00'],
    'jeden řetězec' => [FREE_WINDOW_TIME, FREE_WINDOW_TIME, '2026-11-11T11:00:00+01:00', 've středu 11. listopadu v 10:00'],
]);

it('nesedící čas ani napodruhé a napotřetí neprojde: po třetí chybě kontraktu tah skončí bez karty', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $bad = fn (string $id) => fn () => ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'free_window', 'window_id' => json_decode(RecordingDecision::output('call_slots')->text, true)['body']['windows'][0]['id'], 'starts_at' => ['2026-11-11T07:30:00+01:00']]], $id);
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        $bad('call_first'),
        $bad('call_second'),
        $bad('call_third'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(freeWindowCards($scene->company))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($scene->company))->toHaveCount(1);
});

it('hranice okna: čas přesně na začátku a poslední, který se vejde, projdou', function (string $start, string $phrase) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}.', fn (array $windows) => [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [$start]]], [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(["Můžu {$phrase}."]);
})->with([
    'začátek okna' => ['2026-11-11T08:00:00+01:00', 've středu 11. listopadu v 8:00'],
    'poslední hodina' => ['2026-11-11T15:00:00+01:00', 've středu 11. listopadu v 15:00'],
]);

it('čas v okně platí, i když je jinde v témže okně mezitím obsazeno: kalendář se ptá jen na čas, který Bára říká', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}.', function (array $windows) use ($scene) {
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 14:00+01,2026-11-11 15:00+01)']);

        return [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => [FREE_WINDOW_TIME]]];
    }, [ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu ve středu 11. listopadu v 10:00.']);
});

it('ve firmě se dvěma aktivními členy Bára nehádá, čí okno říct: tah skončí předáním', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $window = new FreeWindow($scene->company->id, $scene->workerId, AppointmentKind::Survey, new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00')), 60);
    Companies::addMember($scene->company, Companies::user());
    $model = FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'free_window', 'window_id' => $window->id, 'starts_at' => []]]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('po schválení karty s cenou odejde čas, který řemeslník viděl, dokud je volný a i když se lhůta posunula', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}, pokládka vyjde {claim:2}.', freeWindowWithPrice($scene), [ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);
    $card = freeWindowCards($scene->company)[0]->id;
    $this->travelTo(Appointments::at('2026-11-10 00:30'));

    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, FREE_WINDOW_WITH_PRICE]);
});

it('čas z karty s cenou se mezi kartou a schválením obsadil, už minul, nebo se už nestihne ověřit: odpověď neodejde', function (Closure $change) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    freeWindowModel('survey', 'Můžu {claim:1}, pokládka vyjde {claim:2}.', freeWindowWithPrice($scene), [ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);
    $card = freeWindowCards($scene->company)[0]->id;
    $change($scene);

    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $settled = CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
})->with([
    'obsadil se' => [fn (Appointments $scene) => $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 10:30+01,2026-11-11 11:00+01)'])],
    'už minul' => [fn () => test()->travelTo(Appointments::at('2026-11-11 10:30'))],
    'po večeru před termínem' => [fn () => test()->travelTo(Appointments::at('2026-11-10 18:00'))],
]);

it('nástroj nabízí tvrzení free_window a Báře už nikde neříkáme, že volné časy neumí', function () {
    $definition = app(ReplyCustomerTool::class)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $claim = array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $kind) => $kind['properties']['kind']['enum'] === ['free_window']))[0];
    $instructions = app(TurnModes::class)->of(AssistantMode::Customer)->instructions();
    $slot = new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 09:00'));
    $refused = HoldTexts::refused('Čas není volný.', [$slot], Timezone::fromName(Appointments::TIMEZONE), null, new WrittenToolTimes);

    expect($claim['required'])->toBe(['kind', 'window_id', 'starts_at'])
        ->and($definition->description)->toContain('tvrzením free_window', 'ask_tradesman')->not->toContain('Další volné časy a časy na práci')
        ->and($instructions)->toContain('free_window', 'ask_tradesman')->not->toContain('Další volné časy a časy na práci')
        ->and($refused)->toContain('Nabídni zákazníkovi volné časy ze scénáře. Na další časy a na práci se podívej přes nástroj list_free_slots a nabídni je z jeho výsledku.')
        ->and(app(TurnTools::class)->budget(AssistantMode::Customer)->violations())->toBe([]);
});
