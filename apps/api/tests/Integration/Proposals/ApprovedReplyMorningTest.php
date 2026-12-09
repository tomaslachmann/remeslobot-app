<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * „Ráno v …“ u karty se zprávou zákazníkovi (#465, rozhodnutí zakladatele 9. 11. 2026: „Ano, nabídnout
 * i u karet“): schválení v noci (22:00–06:00 času firmy) nabídne totéž co „Píšu sám“. Vedle souhlasu je
 * souhlas s volbou ráno a karta nese `morning_at`, začátek okna zpráv firmy. Zpráva pak čeká jako držená
 * tichými hodinami a do té doby jde vrátit; ráno se nepřeověřuje (rozhodnutí 18. 11. 2026: „Nepřeověřovat“).
 * Výchozí okno firmy je Po–Pá 8–18, 3. 11. 2026 je úterý. Exekutor návrhů je konzument logu, proto bez
 * obalující transakce.
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

const MORNING_REPLY = 'V pátek v osm to stihnu.';

/**
 * Vlastník firmy, zákazník, který napsal SMS (místní čas firmy `$local`), a karta s odpovědí na jeho
 * zprávu. Karta tvrdí původ `$origin` (odpověď zákazníkovi `reply`, Hlídač `assistant`) a tah ho dovolí,
 * ledaže dovolí jen `$allowed`. Bez `$replyTo` karta na zprávu zákazníka neodkazuje.
 *
 * @return array{token: string, company: Company, room: string, input: string, person: string, proposal: string}
 */
function morningCard(TestCase $test, string $local, InitiatedBy $origin = InitiatedBy::Reply, ?InitiatedBy $allowed = null, bool $replyTo = true): array
{
    Outbound::at($local);
    FixedTurnOrigins::allow($allowed ?? $origin);
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    $customer = Outbound::customer($company, 'sms');
    $proposal = Proposals::approval($company, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => $origin->value, 'reply' => ['text' => MORNING_REPLY], 'reply_to_input_id' => $replyTo ? $customer['input'] : null,
    ]]);

    return ['token' => $token, 'company' => $company, ...$customer, 'proposal' => $proposal];
}

/**
 * Karta `proposal`, jak ji vidí mobil ve výpisu návrhů.
 *
 * @param  array{token: string, company: Company, proposal: string}  $card
 * @return array<string, mixed>
 */
function morningListed(TestCase $test, array $card): array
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
function morningAnswer(TestCase $test, array $card, array $answer): TestResponse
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
function morningApproved(array $card): RoomMessage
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
function morningReplies(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

/**
 * Co Bára dostane jako slova řemeslníka o vyřízené kartě (šev {@see ApprovalType::spokenAnswer()}, stejný pro
 * záznam v rozhovoru i výtah karet).
 *
 * @param  array{company: Company, proposal: string}  $card
 */
function morningSpoken(array $card): ?string
{
    $proposal = Proposals::load($card['company'], $card['proposal']);

    return CompanyContext::run($card['company']->id, fn () => app(ProposalTypes::class)->get('approval')->spokenAnswer($proposal));
}

/** Zákazníkovi odešla právě jedna SMS a je to schválená odpověď. */
function morningSentOnce(): void
{
    $sent = morningReplies();

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toEndWith(MORNING_REPLY);
}

it('v noci nabídne u karty s odpovědí souhlas na ráno, přes den ne', function (string $local, ?string $morning) {
    $card = morningCard($this, $local);

    $listed = morningListed($this, $card);

    expect($listed['answer_options'])->toBe($morning === null
        ? [['decision' => 'approve'], ['decision' => 'decline']]
        : [['decision' => 'approve'], ['decision' => 'approve', 'morning' => true], ['decision' => 'decline']])
        ->and($listed['morning_at'] ?? null)->toBe($morning);
})->with([
    've 23:30 na středu 8:00' => ['2026-11-03 23:30', '2026-11-04T07:00:00.000000Z'],
    'v 5:30 na téže ráno 8:00' => ['2026-11-04 05:30', '2026-11-04T07:00:00.000000Z'],
    'v pátek ve 23:00 na pondělí 8:00' => ['2026-11-06 23:00', '2026-11-09T07:00:00.000000Z'],
    'v 6:00 už ne' => ['2026-11-04 06:00', null],
    've 21:59 ještě ne' => ['2026-11-03 21:59', null],
    'v poledne ne' => ['2026-11-03 12:00', null],
]);

it('zprávu, kterou tiché hodiny drží i bez volby, ráno nenabídne', function (InitiatedBy $origin, InitiatedBy $allowed, bool $replyTo) {
    $listed = morningListed($this, morningCard($this, '2026-11-03 23:30', $origin, $allowed, $replyTo));

    expect($listed['answer_options'])->toBe([['decision' => 'approve'], ['decision' => 'decline']])
        ->and($listed)->not->toHaveKey('morning_at');
})->with([
    'Hlídač' => [InitiatedBy::Assistant, InitiatedBy::Assistant, true],
    'tvrdí odpověď, tah ji nedovolí' => [InitiatedBy::Reply, InitiatedBy::Assistant, true],
    'odpověď bez zprávy zákazníka' => [InitiatedBy::Reply, InitiatedBy::Reply, false],
]);

it('firma s vypnutým oknem zpráv ráno nenabídne a volbu odmítne hned', function () {
    $card = morningCard($this, '2026-11-03 23:30');
    Outbound::window($card['company'], []);

    $listed = morningListed($this, $card);
    $answered = morningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertUnprocessable();

    expect($listed['answer_options'])->toBe([['decision' => 'approve'], ['decision' => 'decline']])
        ->and($listed)->not->toHaveKey('morning_at')
        ->and($answered->json('code'))->toBe('initiation_closed')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
});

it('karta bez zprávy zákazníkovi ráno nenabízí ani pole nepřijme', function (bool $morning) {
    Proposals::registerTestModules();
    $card = morningCard($this, '2026-11-03 23:30');
    $card['proposal'] = Proposals::approval($card['company'], $card['room']);

    $listed = morningListed($this, $card);
    $answered = morningAnswer($this, $card, ['decision' => 'approve', 'morning' => $morning])->assertUnprocessable();

    expect($listed['answer_options'])->toBe([['decision' => 'approve'], ['decision' => 'decline']])
        ->and($listed)->not->toHaveKey('morning_at')
        ->and($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
})->with(['ráno' => true, 'Poslat' => false]);

it('volba ráno jde jen se souhlasem a jen jako ano, nebo ne', function (array $answer) {
    $card = morningCard($this, '2026-11-03 23:30');

    $answered = morningAnswer($this, $card, $answer)->assertUnprocessable();

    expect($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
})->with([
    'se zamítnutím' => [['decision' => 'decline', 'morning' => true]],
    'se zamítnutím a false' => [['decision' => 'decline', 'morning' => false]],
    'jiná hodnota' => [['decision' => 'approve', 'morning' => 'ráno']],
]);

it('schválená odpověď s volbou ráno čeká do začátku okna a pak odejde jednou beze změny', function () {
    $card = morningCard($this, '2026-11-03 23:30');

    morningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();
    $queued = morningApproved($card);
    Outbound::dispatch('2026-11-04 07:59');
    $sentBefore = morningReplies();
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');

    expect([$queued->status, Outbound::zulu($queued->held_until), $queued->initiated_by])->toBe([OutboundStatus::Queued, '2026-11-04 07:00', InitiatedBy::Reply])
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual(['decision' => 'approve', 'morning' => true])
        ->and($sentBefore)->toBe([])
        ->and(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Sent);
    morningSentOnce();
});

it('Bára dostane pravdu: schválená odpověď čeká a odejde ráno, po odeslání je hotová', function () {
    $card = morningCard($this, '2026-11-06 23:00');
    morningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();
    morningApproved($card);

    $waiting = morningSpoken($card);
    Outbound::dispatch('2026-11-09 08:00');

    expect($waiting)->toBe('Schváleno na ráno: zpráva zákazníkovi čeká a odejde v pondělí 9. listopadu v 8:00.')
        ->and(morningSpoken($card))->toBe('Schváleno, je to hotové.');
});

it('výchozí zůstává Poslat: odpověď schválená v noci bez volby odejde hned', function (array $answer) {
    $card = morningCard($this, '2026-11-03 23:30');

    morningAnswer($this, $card, $answer)->assertOk();
    $queued = morningApproved($card);
    Outbound::dispatch('2026-11-03 23:32');

    expect($queued->held_until)->toBeNull()
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual($answer)
        ->and(morningSpoken($card))->toBe('Schváleno, je to hotové.');
    morningSentOnce();
})->with([
    'bez pole' => [['decision' => 'approve']],
    'morning false' => [['decision' => 'approve', 'morning' => false]],
]);

it('zprávu Hlídače schválenou v noci bez volby drží tiché hodiny a Bára slyší, kdy odejde (rozhodl orchestrátor 9. 12. 2026)', function () {
    $card = morningCard($this, '2026-11-03 23:30', InitiatedBy::Assistant);

    morningAnswer($this, $card, ['decision' => 'approve'])->assertOk();
    $queued = morningApproved($card);

    expect(Outbound::zulu($queued->held_until))->toBe('2026-11-04 07:00')
        ->and(morningSpoken($card))->toBe('Schváleno na ráno: zpráva zákazníkovi čeká a odejde ve středu 4. listopadu v 8:00.');
});

it('odpověď na ráno jde do té doby vrátit a ráno neodejde', function () {
    $card = morningCard($this, '2026-11-03 23:30');
    morningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();
    $queued = morningApproved($card);

    Outbound::at('2026-11-04 03:00');
    expect(Outbound::undo($card['company'], $queued->id)->ok())->toBeTrue();
    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Undone)
        ->and(morningReplies())->toBe([]);
});

it('ráno se nepřeověřuje: odpověď odejde, i když zákazník mezitím napsal', function () {
    $card = morningCard($this, '2026-11-03 23:30');
    morningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();
    $queued = morningApproved($card);

    Outbound::at('2026-11-04 02:00');
    Rooms::receive($card['company'], new IncomingMessage('sms', 'telnyx', (string) Str::uuid7(), 'Ještě jedna věc.', senderAddress: '+420731000111'));
    Outbound::dispatch('2026-11-04 08:00');

    expect(Outbound::message($card['company'], $queued->id)->status)->toBe(OutboundStatus::Sent);
    morningSentOnce();
});
