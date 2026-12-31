<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Tvrzení `slot`, `appointment` a `dated_topic` přes šev tahu s fake modelem (#628). Zakladatel
 * 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“: termín a den jdou na kartu, dokud není #58, s povolením
 * oblasti odejdou samy. Volný čas ze scénáře odejde hned, bez karty (zakladatel 5. 12. 2026, #1789: „Rovnou,
 * bez karty (Doporučeno)“); na kartu ho pošle cena vedle něj nebo „mluvím jen já“. Čas do věty skládá kód. Volné časy jsou podle kalendáře z `Appointments`,
 * „teď“ je pondělí 9. 11. 2026 10:00, čas z kalendáře nejdřív úterý 10. 11. 0:00.
 */

uses(CleanDatabase::class);

const SLOT_FIRST_PHRASE = 'v úterý 10. listopadu v 8:00';

const SLOT_SECOND_PHRASE = 've středu 11. listopadu v 8:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    PriceList::acceptSignatures();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
});

afterEach(function () {
    Turns::repairInserts();
    app()->offsetUnset(AbsenceSource::class);
});

/** @return list<string> id volných časů ze scénáře, který Bára v tahu dostane */
function timeClaimSlots(Appointments $scene): array
{
    return array_map(fn ($slot) => $slot->id, app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots);
}

/** Řemeslník je pryč do `$return`, takže scénář nese téma s dnem návratu. */
function timeClaimAbsentUntil(string $first, string $return): void
{
    app()->instance(AbsenceSource::class, new readonly class($first, $return) implements AbsenceSource
    {
        public function __construct(private string $first, private string $return) {}

        public function forMembership(string $membershipId, TimeRange $range): array
        {
            return [new Absence(LocalDate::fromString($this->first), LocalDate::fromString($this->return), true)];
        }
    });
}

/** @return list<object> karty schválení firmy */
function timeClaimCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return array<string, mixed> tvrzení ceny z potvrzeného ceníku: pošle odpověď na kartu (#1789) */
function timeClaimPrice(Appointments $scene): array
{
    return ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($scene->company, actor: $scene->tradesman()), 'quantity' => 12];
}

const SLOT_PRICE_PHRASE = '4–5 tisíc';

/** @return list<string> texty zpráv řemeslníkovi (oznámení) */
function timeClaimNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->pluck('payload')
        ->map(fn (string $payload) => (string) (json_decode($payload, true)['text'] ?? ''))->all());
}

it('bez povolení odejde nabídka volných časů hned, složená kódem: žádná karta, žádné oznámení, kontrola vidí oporu (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    [$first, $second] = timeClaimSlots($scene);
    $model = FakeModel::swap([ReplyTurns::call('Můžu {claim:1}, nebo {claim:2}.', [['kind' => 'slot', 'slot_id' => $first], ['kind' => 'slot', 'slot_id' => $second]]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute')->not->toContain('gate_decision:propose', 'gate_decision:execute_and_notify')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray(['kind' => 'slot', 'id' => $first, 'starts_at' => '2026-11-10T08:00:00+01:00', 'phrase' => SLOT_FIRST_PHRASE])
        ->and(GrantedAreas::$asked)->not->toContain(SlotClaim::class)
        ->and(timeClaimCards($scene->company))->toBe([])
        ->and(timeClaimNotices($scene->company))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu '.SLOT_FIRST_PHRASE.', nebo '.SLOT_SECOND_PHRASE.'.']);
});

it('volný čas vedle ceny jde bez povolení na kartu a zákazník dostane jen „ověřím a ozvu se“ (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}, pokládka vyjde {claim:2}.', [['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]], timeClaimPrice($scene)]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $payload = json_decode(timeClaimCards($scene->company)[0]->payload, true);

    expect(Turns::steps($scene->company))->toContain('gate_decision:propose')
        ->and($payload['command']['input']['reply']['text'])->toBe('Můžu '.SLOT_FIRST_PHRASE.', pokládka vyjde '.SLOT_PRICE_PHRASE.'.')
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class)->not->toContain(SlotClaim::class)
        ->and(GrantedAreas::$scopes)->each->toBe($scene->customerId)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
});

it('zákazník v režimu „mluvím jen já“: volný čas jde na kartu, sám neodejde (#1789)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    Outbound::silent($scene->company, (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $payload = json_decode(timeClaimCards($scene->company)[0]->payload, true);

    expect(Turns::steps($scene->company))->toContain('gate_decision:propose')
        ->and($payload['command']['input']['reply']['text'])->toBe('Můžu '.SLOT_FIRST_PHRASE.'.')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('čas mimo scénář neodejde ani s povolením: tah skončí předáním a model se znovu neptá', function (Closure $claim) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [$claim($scene)]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(timeClaimNotices($scene->company))->toBe([]);
})->with([
    'vymyšlený čas' => [fn () => ['kind' => 'slot', 'slot_id' => 'survey:neexistuje']],
    'den, který scénář nemá' => [fn () => ['kind' => 'dated_topic', 'topic_id' => 'return_date']],
    'téma bez dne' => [fn () => ['kind' => 'dated_topic', 'topic_id' => 'company_profile']],
]);

// #1668: appointment_id může být z paměti nástrojů a termín se mezitím zrušit; tah nekončí, rada jmenuje get_job_details.
it('termín bez opory neodejde ani s povolením: rada zjistit termíny přes get_job_details, tah pokračuje', function (Closure $id) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $appointment = $id($scene);
    BlindFake::knows($appointment, 'termín bez opory je záměrná příprava testu (cizí, vymyšlený, zrušený)');
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call('Počítáme s vámi {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $appointment]]), ReplyTurns::call('Na který termín se ptáte?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain(AppointmentClaim::UNKNOWN)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Na který termín se ptáte?'])
        ->and(timeClaimNotices($scene->company))->toBe([]);
})->with([
    'vymyšlený termín' => [fn () => '0190a0a0-0000-7000-8000-000000000001'],
    'termín bez platného id' => [fn () => 'nesmysl'],
    'termín jiného zákazníka téže firmy' => [fn (Appointments $scene) => $scene->otherCustomer()->agreed(Appointments::slot('2026-11-12 09:00'))],
    'termín jiné firmy' => [fn () => Appointments::scene(Companies::create('Jiná firma'), '602999888')->agreed(Appointments::slot('2026-11-12 09:00'))],
    'zrušený termín' => [function (Appointments $scene) {
        $id = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
        Appointments::ok($scene->cancel($scene->tradesman(), $id));

        return $id;
    }],
]);

it('termín zákazníka místnosti: čas skládá kód, kontrola vidí stav a s povolením odejde sám', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-12 14:00'));
    BlindFake::knows($id, 'termín z přípravy testu; v rozhovoru je z výsledku get_job_details nebo create_appointment');
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: AppointmentClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Máte to domluvené {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray([
        'kind' => 'appointment', 'id' => $id, 'state' => 'agreed', 'phrase' => 've čtvrtek 12. listopadu ve 14:00', 'job' => 'Koupelna Nováková',
        'parts' => [['starts_at' => '2026-11-12T14:00:00+01:00', 'ends_at' => '2026-11-12T15:00:00+01:00']],
    ])->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Máte to domluvené ve čtvrtek 12. listopadu ve 14:00.']);
});

it('práce o víc částech: do věty jde začátek první části, kontrola vidí všechny', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = Appointments::id($scene->hold($scene->tradesman(), [Appointments::slot('2026-11-12 09:00', 120), Appointments::slot('2026-11-13 09:00', 120)], AppointmentKind::Work));
    BlindFake::knows($id, 'termín z přípravy testu; v rozhovoru je z výsledku get_job_details nebo create_appointment');
    GrantedAreas::install(false);
    $model = FakeModel::swap([ReplyTurns::call('Začneme {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $payload = json_decode(timeClaimCards($scene->company)[0]->payload, true);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0]['parts'])->toHaveCount(2)
        ->and($payload['command']['input']['reply']['text'])->toBe('Začneme ve čtvrtek 12. listopadu v 9:00.');
});

it('termín čekající na řemeslníka Bára neřekne: další pokus s radou, bez karty a bez druhé otázky', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyType: AppointmentClaim::class);
    $model = FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)),
        fn () => ReplyTurns::call('Podržela jsem vám {claim:1}.', [['kind' => 'appointment', 'appointment_id' => HoldTurns::appointments($scene)[0]->id]]),
        ReplyTurns::call('Ověřím to a ozvu se vám.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[1][0])->toStartWith('Tenhle termín ještě čeká, až ho řemeslník potvrdí')
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(timeClaimCards($scene->company))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Ověřím to a ozvu se vám.']);
});

it('čas ze scénáře, který už je termínem tohoto zákazníka: další pokus místo šablony (#812)', function (bool $granted, Closure $advice, Closure $reply, string $body) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    if ($granted) {
        GrantedAreas::install(true);
    }
    $slot = timeClaimSlots($scene)[0];
    $model = FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-10 08:00'), $scene->jobId)),
        ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot]]),
        fn () => $reply(HoldTurns::appointments($scene)[0]->id),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    $result = ReplyTurns::results($model)[1];
    expect($advice($result[0], HoldTurns::appointments($scene)[0]->id))->toBeTrue()
        ->and($result[1])->toBeTrue()
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([$body]);
})->with([
    'čeká na řemeslníka' => [false, fn (string $text) => str_starts_with($text, 'Tenhle termín ještě čeká'), fn () => ReplyTurns::call('Ověřím to a ozvu se vám.', [], 'call_second'), 'Ověřím to a ozvu se vám.'],
    'rovnou domluvený' => [true, fn (string $text, string $id) => str_contains($text, $id), fn (string $id) => ReplyTurns::call('Počítáme s vámi {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $id]], 'call_second'), 'Počítáme s vámi '.SLOT_FIRST_PHRASE.'.'],
]);

it('termín podržený v dřívějším tahu: Bára odkáže na čekající otázku, odpoví a druhá otázka nevznikne', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, $room);
    $sentBefore = count(Turns::outbound($scene->company, $room));
    $appointment = HoldTurns::appointments($scene)[0]->id;
    // Druhá zpráva neposouvá čas, paměť nástrojů první tah nepřehraje; s pamětí to hlídá `CustomerToolMemoryTest`.
    BlindFake::knows($appointment, 'termín z výsledku create_appointment v prvním tahu téže vteřiny');
    $question = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->id);
    Rooms::sms($scene->company, '777123456', 'Tak platí to?');
    $model = FakeModel::swap([
        ReplyTurns::call('Platí to {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $appointment]]),
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $question], id: 'call_wait'),
        ReplyTurns::call('Ověřím to a ozvu se vám.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain('waiting_for')
        ->and(array_column(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), 'kind'))->toBe([ClaimCheck::TRADESMAN_QUESTION])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(timeClaimCards($scene->company))->toBe([])
        ->and(array_slice(array_column(Turns::outbound($scene->company, $room), 'body'), $sentBefore))->toBe(['Ověřím to a ozvu se vám.']);
});

it('Bára termín čekající na řemeslníka zkouší říct znovu a znovu: po třetí chybě kontraktu tah skončí bez karty a bez druhé otázky', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $cite = fn (string $id) => fn () => ReplyTurns::call('Podržela jsem vám {claim:1}.', [['kind' => 'appointment', 'appointment_id' => HoldTurns::appointments($scene)[0]->id]], $id);
    $model = FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)), $cite('call_first'), $cite('call_second'), $cite('call_third'), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(timeClaimCards($scene->company))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::outbound($scene->company, $room))->toHaveCount(1)
        ->and(Turns::outbound($scene->company, $room)[0]['body'])->not->toContain('listopadu');
});

it('den návratu řekne Bára tvrzením o dni: bez povolení na kartu, s povolením odejde', function (bool $granted, string $decision) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    timeClaimAbsentUntil('2026-11-09', '2026-11-13');
    GrantedAreas::install($granted, onlyType: DatedTopicClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Řemeslník je zpátky {claim:1}.', [['kind' => 'dated_topic', 'topic_id' => 'return_date']]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $text = 'Řemeslník je zpátky v pátek 13. listopadu.';

    expect(Turns::steps($scene->company))->toContain("gate_decision:{$decision}")
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray(['kind' => 'dated_topic', 'id' => 'return_date', 'date' => '2026-11-13', 'phrase' => 'v pátek 13. listopadu'])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe($granted ? [$text] : [ReplyTurns::PENDING_TEXT]);
})->with([
    'bez povolení' => [false, 'propose'],
    's povolením' => [true, 'execute_and_notify'],
]);

it('den návratu pod tvrzením info dál neprojde a Bára dostane další pokus', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    timeClaimAbsentUntil('2026-11-09', '2026-11-13');
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call('Je pryč.', [['kind' => 'info', 'topic_id' => 'return_date']]), ReplyTurns::call('Co potřebujete udělat?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo.')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Co potřebujete udělat?']);
});

it('po schválení karty s cenou odejde čas, který řemeslník viděl', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Můžu vám nabídnout {claim:1}, pokládka vyjde {claim:2}.', [['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]], timeClaimPrice($scene)]), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);

    Proposals::answer($scene->company, $scene->workerId, timeClaimCards($scene->company)[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, 'Můžu vám nabídnout '.SLOT_FIRST_PHRASE.', pokládka vyjde '.SLOT_PRICE_PHRASE.'.']);
});

it('nabídka na kartě s cenou platí, dokud je čas volný a v budoucnu: po půlnoci i po uvolnění dřívějšího dne odejde', function (string $free, Closure $change) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    timeClaimAbsentUntil('2026-11-09', '2026-11-11');
    GrantedAreas::install(false);
    $slot = timeClaimSlots($scene)[1];
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}, pokládka vyjde {claim:2}.', [['kind' => 'slot', 'slot_id' => $slot], timeClaimPrice($scene)]), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);
    $card = timeClaimCards($scene->company)[0]->id;
    $change();

    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, "Můžu {$free}, pokládka vyjde ".SLOT_PRICE_PHRASE.'.']);
})->with([
    'po půlnoci se posunula lhůta' => ['ve čtvrtek 12. listopadu v 8:00', fn () => test()->travelTo(Appointments::at('2026-11-10 00:30'))],
    'uvolnil se dřívější den' => ['ve čtvrtek 12. listopadu v 8:00', fn () => timeClaimAbsentUntil('2026-11-01', '2026-11-02')],
]);

it('čas na kartě s cenou se mezi kartou a schválením obsadil nebo termín přesunul: odpověď neodejde', function (Closure $claim, Closure $change) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $made = $claim($scene);
    if (($made['kind'] ?? null) === 'appointment') {
        expect($made['appointment_id'] ?? null)->toBeString('Tvrzení appointment v přípravě testu nemá appointment_id.');
        BlindFake::knows($made['appointment_id'], 'termín z přípravy testu; v rozhovoru je z výsledku get_job_details nebo create_appointment');
    }
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}, pokládka vyjde {claim:2}.', [$made, timeClaimPrice($scene)]), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $room);
    $card = timeClaimCards($scene->company)[0]->id;
    $change($scene, $made);

    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $settled = CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
})->with([
    'volný čas se obsadil' => [
        fn (Appointments $scene) => ['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]],
        fn (Appointments $scene) => $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-10 08:00+01,2026-11-10 16:00+01)']),
    ],
    'řemeslník si zapsal jen část času' => [
        fn (Appointments $scene) => ['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[1]],
        fn (Appointments $scene) => $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 08:30+01,2026-11-11 10:00+01)']),
    ],
    'kalendář přestal být napojený' => [
        fn (Appointments $scene) => ['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]],
        fn () => app()->offsetUnset(AbsenceSource::class),
    ],
    'čas už minul' => [
        fn (Appointments $scene) => ['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]],
        fn () => test()->travelTo(Appointments::at('2026-11-10 13:00')),
    ],
    'čas se už do večera před ním nestihne ověřit' => [
        fn (Appointments $scene) => ['kind' => 'slot', 'slot_id' => timeClaimSlots($scene)[0]],
        fn () => test()->travelTo(Appointments::at('2026-11-09 18:00')),
    ],
    'termín se zrušil' => [
        fn (Appointments $scene) => ['kind' => 'appointment', 'appointment_id' => $scene->agreed(Appointments::slot('2026-11-12 09:00'))],
        fn (Appointments $scene, array $made) => Appointments::ok($scene->cancel($scene->tradesman(), $made['appointment_id'])),
    ],
]);

it('nástroj nabízí zákaznická tvrzení s jedním identifikátorem ve společné strict větvi', function () {
    $definition = app(ReplyCustomerTool::class)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $branches = $schema['properties']['claims']['items']['anyOf'];
    // Společná větev `{kind, id}` nese od #1965 i dohodu (`agreement`): vlastní větev by přetáhla rozpočet strict schémat.
    $kinds = ['info', 'slot', 'appointment', 'accepted_time', 'quote', 'invoice', 'invoice_lines', 'dated_topic', 'corrects_message', 'agreement'];
    $shared = array_values(array_filter($branches, fn (array $branch) => $branch['required'] === ['kind', 'id']));
    $violations = fn (array $claim) => SchemaValidator::violations($definition->parametersSchema, json_encode(['text' => 'Odpověď.', 'claims' => [$claim], 'channel' => null, 'waiting_reply_stands' => null], JSON_THROW_ON_ERROR));

    expect($definition->strict)->toBeTrue()
        ->and($shared)->toHaveCount(1)
        ->and($shared[0]['properties']['kind']['enum'])->toBe($kinds)
        ->and($shared[0]['additionalProperties'])->toBeFalse()
        ->and($violations(['kind' => 'unknown', 'id' => 'example']))->not->toBe([])
        ->and($violations(['kind' => 'tradesman_said', 'id' => 'example']))->not->toBe([])
        ->and($violations(['kind' => 'slot']))->not->toBe([])
        ->and($violations(['kind' => 'slot', 'slot_id' => 'example']))->not->toBe([])
        ->and($definition->description)->toContain('tvrzením slot', 'tvrzením appointment', 'tvrzením dated_topic')->not->toContain('Termín tudy');

    foreach ($kinds as $kind) {
        expect($violations(['kind' => $kind, 'id' => 'example']))->toBe([])
            ->and($shared[0]['properties']['id']['description'])->toContain("\n{$kind}:");
    }
});

it('při schválení platí jen čas, který Bára opravdu nabídla téhle firmě', function () {
    $scene = Appointments::scene();
    $other = Appointments::scene(Companies::create('Jiná firma'), '602999888');
    $foreign = app(Script::class)->for($other->company->id, $other->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots[0]->id;
    $script = app(Script::class)->forApproval($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'));

    expect($script->slot('survey:1:2:'.str_repeat('a', 64)))->toBeNull()
        ->and($script->slot('survey:nesmysl'))->toBeNull()
        ->and($script->slot($foreign))->toBeNull()
        ->and($script->slot(timeClaimSlots($scene)[0])?->data()['starts_at'])->toBe('2026-11-10T08:00:00+01:00');
});
