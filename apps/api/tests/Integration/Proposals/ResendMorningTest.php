<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Steps\AssistantStep;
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
use Tests\TestCase;

/*
 * „Ráno v …“ u karet „Poslat znovu?“ a „Poslat i tak?“ (`resend_message`, #465, rozhodnutí zakladatele
 * 9. 11. 2026: „Ano, nabídnout i u karet“): schválení v noci nabídne totéž co karta s odpovědí. Nový pokus
 * pak počká na okno zpráv firmy jako držený tichými hodinami a do té doby jde vrátit. Zprávu, kterou
 * tiché hodiny drží i bez volby (zpráva Báry, `assistant`), volba nemá. Výchozí okno firmy je Po–Pá 8–18,
 * 3. 11. 2026 je úterý. Exekutor návrhů je konzument logu, proto bez obalující transakce.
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
function resendMorningCard(TestCase $test, string $reason, InitiatedBy $origin = InitiatedBy::Reply, string $day = '2026-11-03'): array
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
function resendMorningListed(TestCase $test, array $card): array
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
function resendMorningAnswer(TestCase $test, array $card, array $answer): TestResponse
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
function resendMorningSpoken(array $card): ?string
{
    $proposal = Proposals::load($card['company'], $card['proposal']);

    return CompanyContext::run($card['company']->id, fn () => app(ProposalTypes::class)->get('approval')->spokenAnswer($proposal));
}

const RESEND_MORNING_OFFERED = [['decision' => 'approve'], ['decision' => 'approve', 'morning' => true], ['decision' => 'decline']];

const RESEND_MORNING_NOT_OFFERED = [['decision' => 'approve'], ['decision' => 'decline']];

it('v noci nabídne u „Poslat znovu?“ i „Poslat i tak?“ souhlas na ráno, přes den ne', function (string $reason, string $local, ?string $morning) {
    $card = resendMorningCard($this, $reason);
    Outbound::at($local);

    $listed = resendMorningListed($this, $card);

    expect($listed['answer_options'])->toBe($morning === null ? RESEND_MORNING_NOT_OFFERED : RESEND_MORNING_OFFERED)
        ->and($listed['morning_at'] ?? null)->toBe($morning);
})->with([
    'Poslat znovu? ve 23:30' => ['unknown', '2026-11-03 23:30', '2026-11-04T07:00:00.000000Z'],
    'Poslat znovu? ve 21:59 ne' => ['unknown', '2026-11-03 21:59', null],
    'Poslat i tak? ve 23:30' => ['expired', '2026-11-04 23:30', '2026-11-05T07:00:00.000000Z'],
    'Poslat i tak? v poledne ne' => ['expired', '2026-11-04 12:00', null],
]);

it('zprávu Báry, kterou tiché hodiny drží i bez volby, ráno nenabídne', function () {
    $card = resendMorningCard($this, 'unknown', InitiatedBy::Assistant);
    Outbound::at('2026-11-03 23:30');

    $listed = resendMorningListed($this, $card);

    expect($listed['answer_options'])->toBe(RESEND_MORNING_NOT_OFFERED)
        ->and($listed)->not->toHaveKey('morning_at');
});

it('firma s vypnutým oknem zpráv ráno nenabídne a volbu odmítne hned', function () {
    $card = resendMorningCard($this, 'unknown');
    Outbound::window($card['company'], []);
    Outbound::at('2026-11-03 23:30');

    $listed = resendMorningListed($this, $card);
    $answered = resendMorningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertUnprocessable();

    expect($listed['answer_options'])->toBe(RESEND_MORNING_NOT_OFFERED)
        ->and($answered->json('code'))->toBe('initiation_closed')
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toBeNull();
});

it('nový pokus s volbou ráno čeká do začátku okna a pak odejde jednou', function (string $reason, string $night, string $morning) {
    $card = resendMorningCard($this, $reason);
    $before = count(TestTransport::$sent);
    Outbound::at("{$night} 23:30");

    resendMorningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();
    $queued = Outbound::message($card['company'], $card['message']);
    Outbound::dispatch("{$morning} 07:59");
    $sentBefore = count(TestTransport::$sent);
    Outbound::dispatch("{$morning} 08:00");
    Outbound::dispatch("{$morning} 08:01");

    expect([$queued->status, $queued->attempt, Outbound::zulu($queued->held_until)])->toBe([OutboundStatus::Queued, 2, "{$morning} 07:00"])
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual(['decision' => 'approve', 'morning' => true])
        ->and($sentBefore)->toBe($before)
        ->and(Outbound::message($card['company'], $card['message']))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount($before + 1);
})->with([
    'Poslat znovu?' => ['unknown', '2026-11-03', '2026-11-04'],
    'Poslat i tak?' => ['expired', '2026-11-04', '2026-11-05'],
]);

it('Bára dostane pravdu: nový pokus čeká a odejde ráno, po odeslání je hotový', function () {
    $card = resendMorningCard($this, 'unknown', day: '2026-11-06');
    Outbound::at('2026-11-06 23:00');
    resendMorningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();

    $waiting = resendMorningSpoken($card);
    Outbound::dispatch('2026-11-09 08:00');

    expect($waiting)->toBe('Schváleno: zpráva zákazníkovi čeká a odejde v pondělí 9. listopadu v 8:00.')
        ->and(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Sent)
        ->and(resendMorningSpoken($card))->toBe('Schváleno, je to hotové.');
});

it('výchozí zůstává Poslat: nový pokus schválený v noci bez volby odejde hned', function (array $answer) {
    $card = resendMorningCard($this, 'unknown');
    $before = count(TestTransport::$sent);
    Outbound::at('2026-11-03 23:30');

    resendMorningAnswer($this, $card, $answer)->assertOk();
    $queued = Outbound::message($card['company'], $card['message']);
    Outbound::dispatch('2026-11-03 23:32');

    expect($queued->held_until)->toBeNull()
        ->and(Proposals::load($card['company'], $card['proposal'])->answer)->toEqual($answer)
        ->and(resendMorningSpoken($card))->toBe('Schváleno, je to hotové.')
        ->and(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Sent)
        ->and(TestTransport::$sent)->toHaveCount($before + 1);
})->with([
    'bez pole' => [['decision' => 'approve']],
    'morning false' => [['decision' => 'approve', 'morning' => false]],
]);

// Karta „Poslat i tak?“: u „Poslat znovu?“ vrácení nového pokusu vrátí zprávu do stavu neznámé ({@see UndoMessage}).
it('nový pokus na ráno jde do té doby vrátit a ráno neodejde', function () {
    $card = resendMorningCard($this, 'expired');
    $before = count(TestTransport::$sent);
    Outbound::at('2026-11-04 23:30');
    resendMorningAnswer($this, $card, ['decision' => 'approve', 'morning' => true])->assertOk();

    Outbound::at('2026-11-05 03:00');
    expect(Outbound::undo($card['company'], $card['message'])->ok())->toBeTrue();
    Outbound::dispatch('2026-11-05 08:00');

    expect(Outbound::message($card['company'], $card['message'])->status)->toBe(OutboundStatus::Undone)
        ->and(TestTransport::$sent)->toHaveCount($before);
});

it('„Poslat i tak?“ po stropu je otázka ke zprávě Báry: ráno nenabízí a volbu odmítne', function () {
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

    $listed = resendMorningListed($this, $card);
    $answered = resendMorningAnswer($this, $card, ['option' => 'send_anyway', 'morning' => true])->assertUnprocessable();

    expect($listed)->not->toHaveKey('morning_at')
        ->and(array_filter($listed['answer_options'], fn (array $option) => array_key_exists('morning', $option)))->toBe([])
        ->and($answered->json('code'))->toBe('invalid_answer')
        ->and(Proposals::load($company, $card['proposal'])->answer)->toBeNull();
});

it('nový pokus na ráno, který čeká přes zakázaný víkend, se hned při zdržení zeptá na víkend jako zařazení', function () {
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

    Proposals::answer($a, Proposals::tradesman($a), $resend->id, ['decision' => 'approve', 'morning' => true]);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    $asked = array_values(array_filter(Outbound::proposals($a), fn (Proposal $question) => ($question->payload['kind'] ?? null) === 'weekend_reminders'));

    expect($resend->payload['command']['type'])->toBe('resend_message')
        ->and(Outbound::zulu(Outbound::message($a, $message->id)->held_until))->toBe('2026-11-07 11:00')
        ->and($asked)->toHaveCount(1);
});

it('souhlas bez volby u zprávy Báry: nový pokus nečeká na ráno kvůli kartě, drží ho jen tiché hodiny hned od zařazení, a Bára slyší, kdy odejde', function () {
    $card = resendMorningCard($this, 'unknown', InitiatedBy::Assistant);
    Outbound::at('2026-11-03 23:30');

    resendMorningAnswer($this, $card, ['decision' => 'approve'])->assertOk();
    $requeued = Outbound::message($card['company'], $card['message']);
    // Věta se čte ještě v okně na vrácení, než zprávu převezme dispečer (review #1865 L4): čekání už musí být zapsané.
    $spoken = resendMorningSpoken($card);
    Outbound::dispatch('2026-11-03 23:32');

    // Zprávu Báry drží tiché hodiny jako každou jinou; nový pokus ji podrží hned jako zařazení. Věta o čekání platí u každé
    // karty, jejíž zpráva čeká (rozhodl orchestrátor 9. 12. 2026), takže Bára slyší pravdu i tady (otevřený bod z #199).
    expect($requeued->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($requeued->held_until))->toBe('2026-11-04 07:00')
        ->and($spoken)->toBe('Schváleno: zpráva zákazníkovi čeká a odejde ve středu 4. listopadu v 8:00.')
        ->and(Outbound::zulu(Outbound::message($card['company'], $card['message'])->held_until))->toBe('2026-11-04 07:00')
        ->and(resendMorningSpoken($card))->toBe('Schváleno: zpráva zákazníkovi čeká a odejde ve středu 4. listopadu v 8:00.');
});

it('firma s vypnutým oknem zpráv: schválené „Poslat znovu?“ u zprávy Báry skončí initiation_closed a karta je neprovedeno', function () {
    $card = resendMorningCard($this, 'unknown', InitiatedBy::Assistant);
    $before = count(TestTransport::$sent);
    Outbound::window($card['company'], []);
    Outbound::at('2026-11-03 23:30');

    resendMorningAnswer($this, $card, ['decision' => 'approve'])->assertOk();
    $discarded = CompanyContext::run($card['company']->id, fn () => AssistantStep::query()->where('proposal_id', $card['proposal'])->where('kind', 'discarded')->first());
    Outbound::dispatch('2026-11-04 08:00');

    // Zprávu Báry dřív stáhl až dispečer; nový pokus ji teď nezařadí vůbec, odmítne ji stejně jako zařazení (review #1865 kolo 2, L2).
    expect(Proposals::load($card['company'], $card['proposal'])->outcome)->toBe(SettlementOutcome::Failed)
        ->and($discarded?->result['reason'])->toBe(QuietHours::initiationClosed()->getMessage())
        ->and(Outbound::message($card['company'], $card['message']))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        ->and(TestTransport::$sent)->toHaveCount($before);
});
