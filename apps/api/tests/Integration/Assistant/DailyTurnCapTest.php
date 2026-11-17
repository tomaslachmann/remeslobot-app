<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Skips\TurnSkips;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Denní strop tahů na zákazníka (#235, K10, návrh §1.3 a §1.6) přes šev tahu s fake modelem: 40 tahů, které
 * spustil zákazník, za den firmy; nad stropem se model nevolá, první podnět dostane šablonu předání a další nic.
 * Tahy `watcher`, `tradesman` a navazující tahy se nepočítají a strop je nezastaví; hovor je jeden tah `phone`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

const CAP_PHONE = '+420777123456';

/** Místnost zákazníka s jednou zprávou, na kterou už tahy odpověděly. */
function capRoom(Company $company): string
{
    return (string) Rooms::sms($company, CAP_PHONE, 'Dobrý den, kape mi baterie.')->roomId;
}

/**
 * `$count` skončených tahů nad místností, zapsaných rovnou (bez modelu); odpověděly na poslední zprávu místnosti,
 * takže další zpráva zákazníka čeká na nový tah. `$createdAt` = `null` je teď. Vrátí ID tahů.
 *
 * @return list<string>
 */
function capTurns(Company $company, string $room, int $count, AssistantMode $mode = AssistantMode::Customer, string $trigger = 'message', ?CarbonImmutable $createdAt = null): array
{
    $answered = CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->orderByDesc('created_at')->orderByDesc('id')->value('id'));
    $ids = [];
    foreach (range(1, $count) as $ignored) {
        $ids[] = $id = (string) Str::uuid7();
        DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
            'id' => $id, 'company_id' => $company->id, 'mode' => $mode->value, 'subject_type' => 'room', 'subject_id' => $room,
            // Tah z podnětů vstup ze zpráv nemá (#1093).
            'trigger' => $trigger, 'last_input_id' => $trigger === CueStart::TRIGGER ? null : $answered, 'agent_version' => 'test-1', 'state' => 'done',
            ...($createdAt === null ? [] : ['created_at' => $createdAt->format('Y-m-d H:i:s.uP')]),
        ]);
    }

    return $ids;
}

/** Nový tah zákazníka nad jeho další zprávou; vrátí tah, který proběhl. */
function capRun(Company $company, string $room, string $body = 'Ještě něco.'): object
{
    Rooms::sms($company, CAP_PHONE, $body);
    Turns::run($company, $room);
    $turns = Turns::all($company);

    return end($turns);
}

/** @return list<array{template: string|null, key: string}> */
function capSent(): array
{
    return array_map(fn (array $sent) => ['template' => RecordingOutbound::template($sent['message']), 'key' => $sent['key']], RecordingOutbound::$sent);
}

/** @return list<string> důvody předání řemeslníkovi v pořadí */
function capReasons(Company $company): array
{
    return array_map(fn (array $handoff) => $handoff['payload']['reason'], Turns::handoffs($company));
}

it('pod stropem tah běží s modelem: 40. tah dne model zavolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY - 1);
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    $turn = capRun($a, $room);

    expect($model->prompts())->toHaveCount(2)
        ->and($turn->error)->toBeNull()
        ->and(capReasons($a))->toBe(['no_customer_reply'])
        ->and(app(DailyTurnCap::class)->reached($a->id, $room))->toBeTrue();
});

it('první podnět nad stropem: model se nezavolá, zákazník jednu šablonu předání a řemeslník předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY);
    $model = FakeModel::swap([]);

    $turn = capRun($a, $room);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and(capSent())->toBe([['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        // Šablona předání odpovědí není, i když jde ze zálohy stropu (#529).
        ->and(RecordingOutbound::$sent[0]['message']->initiatedBy)->toBe(InitiatedBy::Handoff)
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith(ReplyTurns::HANDOFF_TEXT)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'daily_turn_cap', customerNotified: true)]);
});

it('další podněty téhož dne nad stropem: model se nezavolá, zákazník nic, řemeslník předání ke každému', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY);
    $model = FakeModel::swap([]);

    $first = capRun($a, $room, 'Haló?');
    $second = capRun($a, $room, 'Odpovězte!');
    $third = capRun($a, $room, 'Ještě jednou.');

    expect($model->prompts())->toBe([])
        ->and(capSent())->toBe([['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($first->id)]])
        ->and([$second->state, $third->state])->toBe(['done', 'done'])
        ->and(Turns::handoffs($a))->toEqual([
            Turns::handoff($first, 'daily_turn_cap', customerNotified: true),
            Turns::handoff($second, 'over_daily_turn_cap', customerNotified: false),
            Turns::handoff($third, 'over_daily_turn_cap', customerNotified: false),
        ]);
});

it('převzatý tah nad stropem po pádu dopadne stejně: jedna šablona předání, ne mlčení', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY);
    $model = FakeModel::swap([]);
    Rooms::sms($a, CAP_PHONE, 'Haló?');
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($a, $room);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and(capSent())->toBe([['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($turn->id)]])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'daily_turn_cap', customerNotified: true)]);
});

it('do stropu se nepočítají tahy watcher, tradesman ani navazující tahy; model se zavolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY, AssistantMode::Watcher, CueStart::TRIGGER);
    capTurns($a, $room, DailyTurnCap::PER_DAY, AssistantMode::Tradesman);
    capTurns($a, $room, DailyTurnCap::PER_DAY, AssistantMode::Customer, 'proposal');
    capTurns($a, $room, DailyTurnCap::PER_DAY - 1);
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    $turn = capRun($a, $room);

    // Odpověď z modelu neprošla, záloha je běžná `no_customer_reply`, ne strop.
    expect($model->prompts())->toHaveCount(2)
        ->and($turn->error)->toBeNull()
        ->and(capReasons($a))->toBe(['no_customer_reply']);
});

it('tah řemeslníka nad místností po stropu zákazníka běží s modelem a šablonu předání nedostane', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY + 5);
    $call = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), 'Vzkaz z hovoru.', senderAddress: CAP_PHONE));
    $model = FakeModel::swap([Reply::withText('Poznamenáno.')]);
    expect($call->roomId)->toBe($room);

    Turns::run($a, $room, AssistantMode::Tradesman);
    $turns = Turns::all($a);

    expect($model->prompts())->toHaveCount(1)
        ->and(end($turns)->mode)->toBe('tradesman')
        ->and(capSent())->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

// Navazující tah zákazníka po stropu hlídá přes šev `CustomerFollowUpTest`.
it('myslící tah ani tah řemeslníka strop nezastaví', function (AssistantMode $mode, string $trigger) {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY + 3);
    $turn = new AssistantTurn((string) Str::uuid7(), $a->id, $mode, 'room', $room, null, $trigger === CueStart::TRIGGER ? null : (string) Str::uuid7(), 'test-1', CarbonImmutable::now(), $trigger);

    expect(app(TurnSkips::class)->reason($turn))->toBeNull();
})->with([
    'myslící tah' => [AssistantMode::Watcher, CueStart::TRIGGER],
    'tah řemeslníka' => [AssistantMode::Tradesman, 'message'],
]);

it('hovor je jeden tah phone: s 39 tahy zákazníka strop dosáhne a další zpráva dostane šablonu bez modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    capTurns($a, $room, DailyTurnCap::PER_DAY - 2);
    capTurns($a, $room, 1, AssistantMode::Phone);
    $cap = app(DailyTurnCap::class);
    $before = $cap->reached($a->id, $room);
    capTurns($a, $room, 1);
    $model = FakeModel::swap([]);

    $turn = capRun($a, $room);

    expect($before)->toBeFalse()
        ->and($cap->reached($a->id, $room))->toBeTrue()
        ->and($model->prompts())->toBe([])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'daily_turn_cap', customerNotified: true)]);
});

it('strop je na den firmy a na místnost: včerejší tahy ani tahy jiné místnosti a firmy se nepočítají', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Novák elektro');
    $room = capRoom($a);
    $other = (string) Rooms::sms($a, '+420602111222', 'Jiný zákazník.')->roomId;
    $foreign = capRoom($b);
    $timezone = CompanyContext::run($a->id, fn () => Company::current()->timezone);
    $today = $timezone->localDate(CarbonImmutable::now());
    capTurns($a, $room, DailyTurnCap::PER_DAY, createdAt: $timezone->days($today, $today)->start->subSecond());
    capTurns($a, $other, DailyTurnCap::PER_DAY);
    capTurns($b, $foreign, DailyTurnCap::PER_DAY);
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    $turn = capRun($a, $room);

    expect($model->prompts())->toHaveCount(2)
        ->and($turn->error)->toBeNull()
        ->and(capReasons($a))->toBe(['no_customer_reply'])
        ->and(app(DailyTurnCap::class)->reached($a->id, $room))->toBeFalse()
        ->and(app(DailyTurnCap::class)->reached($a->id, $other))->toBeTrue()
        // Firma A cizí místnost nevidí (RLS), strop jiné firmy se jí nepočítá.
        ->and(app(DailyTurnCap::class)->reached($a->id, $foreign))->toBeFalse()
        ->and(app(DailyTurnCap::class)->reached($b->id, $foreign))->toBeTrue();
});

/*
 * Den firmy není den UTC (review #1127, S3): v 00:30 pražského času je v UTC ještě včera, a den změny času má
 * 25 hodin. Tahy mají čas založení z databáze, proto se zapíšou rovnou s časem a tah nad stropem se načte z nich.
 */
it('strop tahů počítá den firmy v jejím pásmu, ne den UTC', function (string $now, string $inside, string $outside, string $next) {
    $zone = 'Europe/Prague';
    $this->travelTo(CarbonImmutable::parse($now, $zone));
    $a = Companies::create('Hájek instalatérství');
    $room = capRoom($a);
    $cap = app(DailyTurnCap::class);
    capTurns($a, $room, DailyTurnCap::PER_DAY, createdAt: CarbonImmutable::parse($outside, $zone));
    // Tahy od další půlnoci firmy patří do dalšího dne (konec dne je výlučný).
    capTurns($a, $room, DailyTurnCap::PER_DAY, createdAt: CarbonImmutable::parse($next, $zone));
    $before = $cap->reached($a->id, $room);
    capTurns($a, $room, DailyTurnCap::PER_DAY, createdAt: CarbonImmutable::parse($inside, $zone));
    [$id] = capTurns($a, $room, 1, createdAt: CarbonImmutable::now());
    $turn = CompanyContext::run($a->id, fn () => TurnRecord::query()->findOrFail($id)->turn());

    expect($before)->toBeFalse()
        ->and($cap->reached($a->id, $room))->toBeTrue()
        ->and(app(TurnSkips::class)->reason($turn))->toBe(FallbackReason::DailyTurnCap);
})->with([
    'v 00:30, kdy je v UTC ještě včera' => ['2026-11-17 00:30', '2026-11-17 00:00', '2026-11-16 23:59:59', '2026-11-18 00:00'],
    'den změny času má 25 hodin' => ['2026-10-25 23:30', '2026-10-25 23:10', '2026-10-24 23:50', '2026-10-26 00:00'],
]);
