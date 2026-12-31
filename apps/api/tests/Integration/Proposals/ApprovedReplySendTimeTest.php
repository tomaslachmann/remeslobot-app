<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Http\Resources\Rooms\RoomMessageResource;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Tlačítko karty se zprávou zákazníkovi říká, kdy zpráva odejde (#2550, ADR 0051, Čas odeslání; scénáře Č1–Č18 z
 * `docs/architektura/dohody-scenare.md`): „hned“ (`send_at: now`), nebo odklad na začátek doby zpráv. V noci (22:00–06:00 času
 * firmy) je první odklad. Odložená zpráva do té doby jde vrátit a nepřeověřuje se (rozhodnutí 18. 11. 2026: „Nepřeověřovat“).
 * Výchozí doba zpráv je Po–Pá 8–18, 3. 11. 2026 je úterý. Exekutor návrhů je konzument logu, proto bez
 * obalující transakce.
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

const SEND_TIME_REPLY = 'V pátek v osm to stihnu.';

/**
 * Vlastník firmy, zákazník, který napsal SMS (místní čas firmy `$local`), a karta s odpovědí na jeho
 * zprávu. Karta tvrdí původ `$origin` (odpověď zákazníkovi `reply`, Hlídač `assistant`) a tah ho dovolí,
 * ledaže dovolí jen `$allowed`. Bez `$replyTo` karta na zprávu zákazníka neodkazuje.
 *
 * @return array{token: string, company: Company, room: string, input: string, person: string, proposal: string}
 */
function sendTimeCard(TestCase $test, string $local, InitiatedBy $origin = InitiatedBy::Reply, ?InitiatedBy $allowed = null, bool $replyTo = true): array
{
    Outbound::at($local);
    FixedTurnOrigins::allow($allowed ?? $origin);
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    $customer = Outbound::customer($company, 'sms');
    $proposal = Proposals::approval($company, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => $origin->value, 'reply' => ['text' => SEND_TIME_REPLY], 'reply_to_input_id' => $replyTo ? $customer['input'] : null,
    ]]);

    return ['token' => $token, 'company' => $company, ...$customer, 'proposal' => $proposal];
}

/**
 * Karta `proposal`, jak ji vidí mobil ve výpisu návrhů.
 *
 * @param  array{token: string, company: Company, proposal: string}  $card
 * @return array<string, mixed>
 */
function sendTimeListed(TestCase $test, array $card): array
{
    $list = $test->withToken($card['token'])->getJson("/api/companies/{$card['company']->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
    $listed = array_values(array_filter((array) $list->json('proposals'), fn (array $proposal) => $proposal['id'] === $card['proposal']));
    expect($listed)->toHaveCount(1);

    return $listed[0];
}

/**
 * Řemeslník odpoví na kartu, jak odpovídá telefon.
 *
 * @param  array{token: string, company: Company, proposal: string}  $card
 * @param  array<string, mixed>  $answer
 * @return TestResponse<Response>
 */
function sendTimeAnswer(TestCase $test, array $card, array $answer): TestResponse
{
    $answered = $test->withToken($card['token'])
        ->postJson("/api/companies/{$card['company']->id}/proposals/{$card['proposal']}/answer", ['answer' => $answer], IdempotencyKey::header());
    ApiContract::matches($answered, 'POST', '/companies/{company}/proposals/{proposal}/answer');

    return $answered;
}

/**
 * Exekutor návrhů provede schválení; vrátí odchozí zprávu karty.
 *
 * @param  array{company: Company, room: string, proposal: string}  $card
 */
function sendTimeApproved(array $card): RoomMessage
{
    app(EventConsumers::class)->run();
    $sent = array_values(array_filter(Outbound::outgoing($card['company'], $card['room']), fn (RoomMessage $message) => $message->proposal_id === $card['proposal']));
    expect($sent)->toHaveCount(1);

    return $sent[0];
}

/**
 * SMS, které zákazníkovi odešly. První zpráva Báry v kanálu začne oznámením AI (ADR 0033), text odpovědi
 * za ním je beze změny.
 *
 * @return list<string>
 */
function sendTimeReplies(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

/**
 * Co Bára dostane jako slova řemeslníka o vyřízené kartě (šev {@see ApprovalType::spokenAnswer()}, stejný pro
 * záznam v rozhovoru i výtah karet).
 *
 * @param  array{company: Company, proposal: string}  $card
 */
function sendTimeSpoken(array $card): ?string
{
    $proposal = Proposals::load($card['company'], $card['proposal']);

    return CompanyContext::run($card['company']->id, fn () => app(ProposalTypes::class)->get('approval')->spokenAnswer($proposal));
}

/** Zákazníkovi odešla právě jedna SMS a je to schválená odpověď. */
function sendTimeSentOnce(): void
{
    $sent = sendTimeReplies();

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toEndWith(SEND_TIME_REPLY);
}

it('nabídne „hned“ a odklad s časem; v noci je první odklad, v době zpráv je jen „hned“', function (string $local, ?string $at, ?string $spoken, bool $night) {
    $card = sendTimeCard($this, $local);

    $listed = sendTimeListed($this, $card);

    $now = ['decision' => 'approve', 'send_at' => 'now'];
    $later = ['decision' => 'approve', 'send_at' => $at];
    expect($listed['answer_options'])->toBe([...($at === null ? [$now] : ($night ? [$later, $now] : [$now, $later])), ['decision' => 'decline']])
        ->and($listed['send_time'] ?? null)->toBe($at === null ? null : ['later' => ['at' => $at, 'spoken' => $spoken], 'night' => $night, 'too_late' => null]);
})->with([
    'Č1 úterý 15:00' => ['2026-11-03 15:00', null, null, false],
    'Č3 úterý 19:30' => ['2026-11-03 19:30', '2026-11-04T07:00:00Z', 'zítra v 8:00', false],
    'úterý 21:59, minutu před nocí' => ['2026-11-03 21:59', '2026-11-04T07:00:00Z', 'zítra v 8:00', false],
    'Č4 úterý 23:00' => ['2026-11-03 23:00', '2026-11-04T07:00:00Z', 'ráno v 8:00', true],
    'po půlnoci téhož dne' => ['2026-11-04 05:30', '2026-11-04T07:00:00Z', 'ráno v 8:00', true],
    'v 6:00 noc končí' => ['2026-11-04 06:00', '2026-11-04T07:00:00Z', 'ráno v 8:00', false],
    'Č6 pátek 23:00' => ['2026-11-06 23:00', '2026-11-09T07:00:00Z', 'v pondělí v 8:00', true],
    '#2546 sobota večer' => ['2026-11-07 20:00', '2026-11-09T07:00:00Z', 'v pondělí v 8:00', false],
    'Č11 svátek ve středu 10:00' => ['2026-10-28 10:00', '2026-10-29T07:00:00Z', 'zítra v 8:00', false],
]);

it('v noci se začátkem doby zpráv odpoledne karta neříká „ráno“', function () {
    $card = sendTimeCard($this, '2026-11-03 23:00');
    Outbound::window($card['company'], array_fill_keys([1, 2, 3, 4, 5], [['13:00', '18:00']]));

    expect(sendTimeListed($this, $card)['send_time'] ?? null)->toBe(['later' => ['at' => '2026-11-04T12:00:00Z', 'spoken' => 'zítra ve 13:00'], 'night' => true, 'too_late' => null]);
});

it('zpráva, kterou Bára zahájila sama, nabízí totéž; „hned“ od řemeslníka platí i pro ni, odklad čeká', function (InitiatedBy $origin, InitiatedBy $allowed, bool $replyTo, string $local, bool $later, ?string $held) {
    $card = sendTimeCard($this, $local, $origin, $allowed, $replyTo);

    sendTimeAnswer($this, $card, SendAt::chosen($card['company'], $card['proposal'], $later))->assertOk();
    $queued = sendTimeApproved($card);
    Outbound::dispatch(CarbonImmutable::parse($local)->addMinutes(2)->format('Y-m-d H:i'));

    expect([Outbound::zulu($queued->held_until), Outbound::message($card['company'], $queued->id)->status])->toBe([$held, $held === null ? OutboundStatus::Sent : OutboundStatus::Queued]);
})->with([
    'Hlídač' => [InitiatedBy::Assistant, InitiatedBy::Assistant, true],
    'tvrdí odpověď, tah ji nedovolí' => [InitiatedBy::Reply, InitiatedBy::Assistant, true],
    'odpověď bez zprávy zákazníka' => [InitiatedBy::Reply, InitiatedBy::Reply, false],
])->with([
    'v noci hned' => ['2026-11-03 23:30', false, null],
    'v noci odklad' => ['2026-11-03 23:30', true, '2026-11-04 07:00'],
    'v sobotu hned' => ['2026-11-07 20:00', false, null],
]);

it('firma bez doby zpráv: v noci jde jen „hned“, a to i u zprávy Báry samé; vymyšlený odklad neprojde', function (InitiatedBy $origin) {
    $card = sendTimeCard($this, '2026-11-03 23:30', $origin);
    Outbound::window($card['company'], []);

    $listed = sendTimeListed($this, $card);
    $refused = sendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => '2026-11-04T07:00:00Z'])->assertUnprocessable();
    sendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => 'now'])->assertOk();
    $queued = sendTimeApproved($card);

    expect($listed['answer_options'])->toBe([['decision' => 'approve', 'send_at' => 'now'], ['decision' => 'decline']])
        ->and($refused->json('code'))->toBe('send_time_changed')
        ->and($queued->held_until)->toBeNull();
})->with(['odpověď' => InitiatedBy::Reply, 'Hlídač' => InitiatedBy::Assistant]);

it('karta bez zprávy zákazníkovi čas nenabízí ani nepřijme', function (string $sendAt) {
    Proposals::registerTestModules();
    $card = sendTimeCard($this, '2026-11-03 23:30');
    $card['proposal'] = Proposals::approval($card['company'], $card['room']);

    $listed = sendTimeListed($this, $card);
    $answered = sendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => $sendAt])->assertUnprocessable();

    expect($listed['answer_options'])->toBe([['decision' => 'approve'], ['decision' => 'decline']])
        ->and($listed)->not->toHaveKey('send_time')
        ->and($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
})->with(['odklad' => '2026-11-04T07:00:00Z', 'hned' => 'now']);

it('čas jde jen se souhlasem a jen jako „hned“ nebo okamžik', function (array $answer) {
    $card = sendTimeCard($this, '2026-11-03 23:30');

    $answered = sendTimeAnswer($this, $card, $answer)->assertUnprocessable();

    expect($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
})->with([
    'se zamítnutím' => [['decision' => 'decline', 'send_at' => 'now']],
    'odklad se zamítnutím' => [['decision' => 'decline', 'send_at' => '2026-11-04T07:00:00Z']],
    'slovo' => [['decision' => 'approve', 'send_at' => 'ráno']],
    'není text' => [['decision' => 'approve', 'send_at' => true]],
]);

it('souhlas, který neřekl kdy, neprojde, když je na výběr, a nic neodešle; v době zpráv projde', function (string $local, int $status) {
    $card = sendTimeCard($this, $local);

    $answered = sendTimeAnswer($this, $card, ['decision' => 'approve'])->assertStatus($status);
    app(EventConsumers::class)->run();

    expect($answered->json('code'))->toBe($status === 200 ? null : 'send_time_missing')
        ->and(Proposals::load($card['company'], $card['proposal'])->status === ProposalStatus::Pending)->toBe($status !== 200)
        ->and(Outbound::outgoing($card['company'], $card['room']))->toHaveCount($status === 200 ? 1 : 0);
})->with(['v noci' => ['2026-11-03 23:30', 422], 'večer' => ['2026-11-03 19:30', 422], 'v poledne' => ['2026-11-03 12:00', 200]]);

it('Č18: ve 23:00 vyřídí „jo, pošli“ první tlačítko a „pošli to hned“ odešle hned; souhlas bez času se větou nezapíše', function (string $said, int $choice, ?string $held) {
    $card = sendTimeCard($this, '2026-11-03 23:00');
    $offered = SendAt::offered($card['company'], Proposals::load($card['company'], $card['proposal']));
    $member = Proposals::tradesman($card['company']);
    $say = fn (array $answer): Result => app(Actions::class)->run(Actor::assistantFor($card['company']->id, $member), new AnswerCardBySentence($card['proposal'], $answer, $said, $said), (string) Str::uuid7());

    $bare = $say(['decision' => 'approve']);
    $said = $say($offered[$choice]);

    expect($bare->ok())->toBeFalse()
        ->and($said->ok())->toBeTrue((string) $said->reason)
        ->and(Outbound::zulu(sendTimeApproved($card)->held_until))->toBe($held);
})->with([['Jo, pošli to.', 0, '2026-11-04 07:00'], ['Pošli to hned.', 1, null]]);

it('„Poslat hned“ z 20:59 odešle hned i ve 21:01, kdy už doba zpráv skončila', function (InitiatedBy $origin) {
    $card = sendTimeCard($this, '2026-11-03 20:59', $origin);
    Outbound::window($card['company'], array_fill_keys([1, 2, 3, 4, 5], [['08:00', '21:00']]));
    $button = SendAt::now($card['company'], $card['proposal']);

    Outbound::at('2026-11-03 21:01');
    sendTimeAnswer($this, $card, $button)->assertOk();

    expect(sendTimeApproved($card)->held_until)->toBeNull();
})->with(['odpověď' => InitiatedBy::Reply, 'Hlídač' => InitiatedBy::Assistant]);

it('odklad ťuknutý později drží slib z tlačítka, a když ho nedrží, neodešle nic a karta nabídne nový čas', function (string $tapped, ?array $week, bool $kept) {
    $card = sendTimeCard($this, '2026-11-03 21:59');
    $button = SendAt::later($card['company'], $card['proposal']);
    if ($week !== null) {
        Outbound::window($card['company'], array_fill_keys([1, 2, 3, 4, 5], $week));
    }
    Outbound::at($tapped);

    $answered = sendTimeAnswer($this, $card, $button)->assertStatus($kept ? 200 : 422);
    app(EventConsumers::class)->run();

    expect($answered->json('code'))->toBe($kept ? null : 'send_time_changed')
        ->and(Outbound::outgoing($card['company'], $card['room']))->toHaveCount($kept ? 1 : 0);
    if (! $kept) {
        expect(sendTimeListed($this, $card)['answer_options'])->not->toContain($button);
    }
})->with([
    'po začátku noci' => ['2026-11-03 22:01', null, true],
    'až po otevření doby zpráv' => ['2026-11-04 08:01', null, true],
    'doba zpráv se posunula na 9:00' => ['2026-11-03 22:01', [['09:00', '18:00']], false],
    'ťuknuto po konci dalšího dne' => ['2026-11-04 19:00', null, false],
]);

it('čekající zpráva řekne v historii místnosti, kdy odejde (T9); po odeslání už ne', function () {
    $card = sendTimeCard($this, '2026-11-06 23:00');
    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = sendTimeApproved($card);
    $shown = function () use ($card, $queued): array {
        $history = $this->withToken($card['token'])->getJson("/api/companies/{$card['company']->id}/rooms/{$card['room']}/messages")->assertOk();
        ApiContract::matches($history, 'GET', '/companies/{company}/rooms/{room}/messages');

        return array_find((array) $history->json('messages'), fn (array $message): bool => $message['id'] === $queued->id) ?? [];
    };

    $waiting = $shown();
    Outbound::dispatch('2026-11-09 08:00');

    expect($waiting['leaves'] ?? null)->toBe(['at' => '2026-11-09T07:00:00.000000Z', 'spoken' => 'v pondělí v 8:00'])
        ->and($shown())->not->toHaveKey('leaves');
});

it('čas odeslání se řídí hodinami databáze (#756) a zpráva, která by do té doby přestala platit, ho neříká: stáhne se', function () {
    $card = sendTimeCard($this, '2026-11-06 23:00');
    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = sendTimeApproved($card);
    $leaves = fn (): ?array => CompanyContext::run($card['company']->id, fn (): ?array => new RoomMessageResource(RoomMessage::query()->findOrFail($queued->id))->resolve()['leaves'] ?? null);
    Outbound::skewed('2026-11-06 23:05', '2026-11-09 09:00');
    $waiting = $leaves();
    CompanyActions::run($card['company'], new RunStatement('update room_messages set valid_until = held_until where id = ?', [$queued->id]));

    expect($waiting['spoken'] ?? null)->toBe('v pondělí v 8:00')
        ->and($leaves())->toBeNull();
});

it('odložená odpověď čeká do začátku okna a pak odejde jednou beze změny', function () {
    $card = sendTimeCard($this, '2026-11-03 23:30');

    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = sendTimeApproved($card);
    Outbound::dispatch('2026-11-04 07:59');
    $sentBefore = sendTimeReplies();
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');

    expect([$queued->status, Outbound::zulu($queued->held_until), $queued->initiated_by])->toBe([OutboundStatus::Queued, '2026-11-04 07:00', InitiatedBy::Reply])
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual(['decision' => 'approve', 'send_at' => '2026-11-04T07:00:00Z'])
        ->and($sentBefore)->toBe([])
        ->and(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Sent);
    sendTimeSentOnce();
});

it('Bára dostane pravdu: odložená odpověď čeká a odejde v čase z tlačítka, po odeslání je hotová', function () {
    $card = sendTimeCard($this, '2026-11-06 23:00');
    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    sendTimeApproved($card);

    $waiting = sendTimeSpoken($card);
    Outbound::dispatch('2026-11-09 08:00');

    expect($waiting)->toBe('Schváleno: zpráva zákazníkovi čeká a odejde v pondělí 9. listopadu v 8:00.')
        ->and(sendTimeSpoken($card))->toBe('Schváleno, je to hotové.');
});

it('„hned“ v noci odejde hned', function () {
    $card = sendTimeCard($this, '2026-11-03 23:30');

    sendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => 'now'])->assertOk();
    $queued = sendTimeApproved($card);
    Outbound::dispatch('2026-11-03 23:32');

    expect($queued->held_until)->toBeNull()
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual(['decision' => 'approve', 'send_at' => 'now'])
        ->and(sendTimeSpoken($card))->toBe('Schváleno, je to hotové.');
    sendTimeSentOnce();
});

it('Č14: odložená odpověď jde do té doby vrátit a pak neodejde', function () {
    $card = sendTimeCard($this, '2026-11-03 23:30');
    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = sendTimeApproved($card);

    Outbound::at('2026-11-04 03:00');
    expect(Outbound::undo($card['company'], $queued->id)->ok())->toBeTrue();
    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Undone)
        ->and(sendTimeReplies())->toBe([]);
});

it('po odkladu se nepřeověřuje: odpověď odejde, i když zákazník mezitím napsal', function () {
    $card = sendTimeCard($this, '2026-11-03 23:30');
    sendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = sendTimeApproved($card);

    Outbound::at('2026-11-04 02:00');
    Rooms::receive($card['company'], new IncomingMessage('sms', 'telnyx', (string) Str::uuid7(), 'Ještě jedna věc.', senderAddress: '+420731000111'));
    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Sent);
    sendTimeSentOnce();
});
