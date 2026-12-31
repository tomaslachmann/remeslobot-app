<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\TestCase;

/*
 * Čas odeslání u karet „Poslat znovu?“ a „Poslat i tak?“ (`resend_message`, #465, #2550): tlačítka říkají totéž co u karty
 * s odpovědí. Odložený nový pokus počká na dobu zpráv a do té doby jde vrátit; „hned“ od řemeslníka platí i pro zprávu, kterou
 * Bára zahájila sama (`assistant`). Výchozí doba zpráv je Po–Pá 8–18, 3. 11. 2026 je úterý. Exekutor návrhů je konzument
 * logu, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a e-mail zákazníkovi s původem `$origin`, zařazený v `$day` v 10:00, který neodešel: o
 * `unknown` se ani po dohledání neví, jestli došel („Poslat znovu?“), `expired` dispečer stáhl, protože ho
 * poprvé zkusil až po 24 h („Poslat i tak?“). Vrátí i kartu, kterou k němu Bára položila.
 *
 * @return array{token: string, company: Company, message: string, proposal: string}
 */
function resendTimeCard(TestCase $test, string $reason, InitiatedBy $origin = InitiatedBy::Reply, string $day = '2026-11-03'): array
{
    Outbound::at("{$day} 10:00");
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    $customer = Outbound::customer($company, 'email');
    $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, $origin, $customer['input']));

    if ($reason === 'unknown') {
        TestTransport::$send = 'timeout';
        foreach (range(1, Dispatcher::LOOKUPS + 1) as $minute) {
            Outbound::dispatch(sprintf('%s 10:%02d', $day, $minute));
        }
        TestTransport::$send = 'sent';
    } else {
        Outbound::dispatch(CarbonImmutable::parse($day)->addDay()->format('Y-m-d').' 10:05');
    }
    app(EventConsumers::class)->run();
    $cards = array_values(array_filter(Outbound::proposals($company), fn (Proposal $card) => ($card->payload['command']['type'] ?? null) === 'resend_message'));
    expect($cards)->toHaveCount(1);

    return ['token' => $token, 'company' => $company, 'message' => $message->id, 'proposal' => $cards[0]->id];
}

/**
 * Karta, jak ji vidí mobil ve výpisu návrhů.
 *
 * @param  array{token: string, company: Company, proposal: string}  $card
 * @return array<string, mixed>
 */
function resendTimeListed(TestCase $test, array $card): array
{
    $list = $test->withToken($card['token'])->getJson("/api/companies/{$card['company']->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
    $listed = array_values(array_filter((array) $list->json('proposals'), fn (array $proposal) => $proposal['id'] === $card['proposal']));
    expect($listed)->toHaveCount(1);

    return $listed[0];
}

/**
 * Řemeslník odpoví na kartu, jak odpovídá telefon, a exekutor návrhů ji provede.
 *
 * @param  array{token: string, company: Company, proposal: string}  $card
 * @param  array<string, mixed>  $answer
 * @return TestResponse<Response>
 */
function resendTimeAnswer(TestCase $test, array $card, array $answer): TestResponse
{
    $answered = $test->withToken($card['token'])
        ->postJson("/api/companies/{$card['company']->id}/proposals/{$card['proposal']}/answer", ['answer' => $answer], IdempotencyKey::header());
    ApiContract::matches($answered, 'POST', '/companies/{company}/proposals/{proposal}/answer');
    app(EventConsumers::class)->run();

    return $answered;
}

/**
 * Slova řemeslníka o vyřízené kartě pro Báru ({@see ApprovalType::spokenAnswer()}).
 *
 * @param  array{company: Company, proposal: string}  $card
 */
function resendTimeSpoken(array $card): ?string
{
    $proposal = Proposals::load($card['company'], $card['proposal']);

    return CompanyContext::run($card['company']->id, fn () => app(ProposalTypes::class)->get('approval')->spokenAnswer($proposal));
}

it('„Poslat znovu?“ i „Poslat i tak?“ nabídnou „hned“ a odklad s časem, v noci odklad první', function (string $reason, InitiatedBy $origin, string $local, ?string $at, bool $night) {
    $card = resendTimeCard($this, $reason, $origin);
    Outbound::at($local);

    $listed = resendTimeListed($this, $card);

    $now = ['decision' => 'approve', 'send_at' => 'now'];
    $later = ['decision' => 'approve', 'send_at' => $at];
    expect($listed['answer_options'])->toBe([...($at === null ? [$now] : ($night ? [$later, $now] : [$now, $later])), ['decision' => 'decline']])
        ->and($listed['send_time']['later']['at'] ?? null)->toBe($at);
})->with([
    'Poslat znovu? ve 23:30' => ['unknown', InitiatedBy::Reply, '2026-11-03 23:30', '2026-11-04T07:00:00Z', true],
    'Poslat znovu? ve 21:59' => ['unknown', InitiatedBy::Reply, '2026-11-03 21:59', '2026-11-04T07:00:00Z', false],
    'zpráva Báry ve 23:30' => ['unknown', InitiatedBy::Assistant, '2026-11-03 23:30', '2026-11-04T07:00:00Z', true],
    'Poslat i tak? ve 23:30' => ['expired', InitiatedBy::Reply, '2026-11-04 23:30', '2026-11-05T07:00:00Z', true],
    'Poslat i tak? v poledne' => ['expired', InitiatedBy::Reply, '2026-11-04 12:00', null, false],
]);

it('firma bez doby zpráv nabídne jen „hned“ a vymyšlený odklad odmítne', function () {
    $card = resendTimeCard($this, 'unknown');
    Outbound::window($card['company'], []);
    Outbound::at('2026-11-03 23:30');

    $listed = resendTimeListed($this, $card);
    $answered = resendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => '2026-11-04T07:00:00Z'])->assertUnprocessable();

    expect($listed['answer_options'])->toBe([['decision' => 'approve', 'send_at' => 'now'], ['decision' => 'decline']])
        ->and($answered->json('code'))->toBe('send_time_changed')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
});

it('odložený nový pokus čeká do začátku okna a pak odejde jednou', function (string $reason, string $night, string $morning) {
    $card = resendTimeCard($this, $reason);
    $before = count(TestTransport::$sent);
    Outbound::at("{$night} 23:30");

    resendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();
    $queued = Outbound::message($card['company'], $card['message']);
    Outbound::dispatch("{$morning} 07:59");
    $sentBefore = count(TestTransport::$sent);
    Outbound::dispatch("{$morning} 08:00");
    Outbound::dispatch("{$morning} 08:01");

    expect([$queued->status, $queued->attempt, Outbound::zulu($queued->held_until)])->toBe([OutboundStatus::Queued, 2, "{$morning} 07:00"])
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual(['decision' => 'approve', 'send_at' => "{$morning}T07:00:00Z"])
        ->and($sentBefore)->toBe($before)
        ->and(Outbound::message($card['company'], $card['message']))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount($before + 1);
})->with([
    'Poslat znovu?' => ['unknown', '2026-11-03', '2026-11-04'],
    'Poslat i tak?' => ['expired', '2026-11-04', '2026-11-05'],
]);

it('Bára dostane pravdu: nový pokus čeká a odejde ráno, po odeslání je hotový', function () {
    $card = resendTimeCard($this, 'unknown', day: '2026-11-06');
    Outbound::at('2026-11-06 23:00');
    resendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();

    $waiting = resendTimeSpoken($card);
    Outbound::dispatch('2026-11-09 08:00');

    expect($waiting)->toBe('Schváleno: zpráva zákazníkovi čeká a odejde v pondělí 9. listopadu v 8:00.')
        ->and(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Sent)
        ->and(resendTimeSpoken($card))->toBe('Schváleno, je to hotové.');
});

it('„hned“ v noci: nový pokus odejde hned, i u zprávy, kterou Bára zahájila sama', function (InitiatedBy $origin, bool $window) {
    $card = resendTimeCard($this, 'unknown', $origin);
    $before = count(TestTransport::$sent);
    if (! $window) {
        Outbound::window($card['company'], []);
    }
    Outbound::at('2026-11-03 23:30');

    resendTimeAnswer($this, $card, ['decision' => 'approve', 'send_at' => 'now'])->assertOk();
    $queued = Outbound::message($card['company'], $card['message']);
    Outbound::dispatch('2026-11-03 23:32');

    expect($queued->held_until)->toBeNull()
        ->and(resendTimeSpoken($card))->toBe('Schváleno, je to hotové.')
        ->and(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Sent)
        ->and(TestTransport::$sent)->toHaveCount($before + 1);
})->with([
    'odpověď' => [InitiatedBy::Reply, true],
    'zpráva Báry' => [InitiatedBy::Assistant, true],
    'zpráva Báry ve firmě bez doby zpráv' => [InitiatedBy::Assistant, false],
]);

// Karta „Poslat i tak?“: u „Poslat znovu?“ vrácení nového pokusu vrátí zprávu do stavu neznámé ({@see UndoMessage}).
it('odložený nový pokus jde do té doby vrátit a pak neodejde', function () {
    $card = resendTimeCard($this, 'expired');
    $before = count(TestTransport::$sent);
    Outbound::at('2026-11-04 23:30');
    resendTimeAnswer($this, $card, SendAt::later($card['company'], $card['proposal']))->assertOk();

    Outbound::at('2026-11-05 03:00');
    expect(Outbound::undo($card['company'], $card['message'])->ok())->toBeTrue();
    Outbound::dispatch('2026-11-05 08:00');

    expect(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Undone)
        ->and(TestTransport::$sent)->toHaveCount($before);
});

it('„Poslat i tak?“ po stropu je otázka ke zprávě Báry: čas nenabízí a odmítne ho', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $customer = Outbound::customer($company, 'sms', '+420731000222');
    array_map(fn () => Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant), range(1, 4));
    Outbound::dispatch('2026-11-03 10:20');
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    $limit = array_values(array_filter(Outbound::proposals($company), fn (Proposal $card) => ($card->payload['kind'] ?? null) === 'initiated_limit'));
    expect($limit)->toHaveCount(1);
    $card = ['token' => $token, 'company' => $company, 'proposal' => $limit[0]->id];
    Outbound::at('2026-11-03 23:30');

    $listed = resendTimeListed($this, $card);
    $answered = resendTimeAnswer($this, $card, ['option' => 'send_anyway', 'send_at' => 'now'])->assertUnprocessable();

    expect($listed)->not->toHaveKey('send_time')
        ->and(array_filter($listed['answer_options'], fn (array $option) => array_key_exists('send_at', $option)))->toBe([])
        ->and($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($company, $card['proposal'])->answer)->toBeNull();
});

it('Č17: připomínka sobotního termínu by po víkendu bez zpráv přišla pozdě: jde jen „hned“ a karta řekne proč', function () {
    Outbound::at('2026-11-06 10:00');
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);
    $customer = Outbound::customer($a, 'email');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-07 12:00'), InitiatedBy::Reply, $customer['input']));
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 1) as $minute) {
        Outbound::dispatch(sprintf('2026-11-06 10:%02d', $minute));
    }
    TestTransport::$send = 'sent';
    $resend = Outbound::proposals($a)[0];
    Outbound::at('2026-11-06 23:30');

    $offer = CompanyContext::run($a->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->answerOptions($resend));

    expect($resend->payload['command']['type'])->toBe('resend_message')
        ->and($offer->choices)->toBe([['decision' => 'approve', 'send_at' => 'now'], ['decision' => 'decline']])
        ->and([$offer->sendTime?->tooLate, $offer->sendTime?->spoken, $offer->sendTime?->later()])->toBe([true, 'v pondělí v 8:00', null])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown);
});
