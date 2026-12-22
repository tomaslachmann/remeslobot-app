<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;

/*
 * Společný strop pokusů nástrojů termínů (#2064 D1) a odmítnutí cesty (#2051): odmítnutí před kontrolou pokus
 * nespotřebuje, takže tah nezamkne zprávu jinému zákazníkovi. Přes šev tahu s falešným modelem.
 *
 * | tři odmítnutí u dvou zákazníků, pak platné zrušení u třetího | chování |
 * |---|---|
 * | nabídka / přesun × zákaz kontaktu a „mluvím jen já“ | karta zrušení vznikne, bez „znovu to nezkoušej“ |
 * | zrušení × termín, který už je zrušený (zákaz zrušení neodmítá, #2064 díl 3) | totéž |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->first = Appointments::scene();
    $this->second = $this->first->otherCustomer('602333444');
    $this->third = $this->first->otherCustomer();
    $this->ids = [
        $this->first->agreed(Appointments::slot('2026-11-11 09:00')),
        $this->second->agreed(Appointments::slot('2026-11-12 09:00')),
        $this->third->agreed(Appointments::slot('2026-11-13 09:00')),
    ];
    HoldTurns::consumers();
    Turns::drainEvents();
    foreach ([...$this->ids, $this->first->jobId, $this->second->jobId] as $id) {
        BlindFake::knows($id, 'termín nebo zakázka z přípravy testu; čtení, ze kterého by je Bára měla, test vynechává');
    }
});

afterEach(fn () => Turns::repairInserts());

/** První zákazník si zprávy nepřeje, u druhého mluví jen řemeslník. */
function attemptsBanned(mixed $test): void
{
    expect(CompanyActions::run($test->first->company, new SetContactRefusal($test->first->customerId, true))->ok())->toBeTrue();
    Outbound::silent($test->second->company, $test->second->customerId);
}

/** Termíny prvních dvou zákazníků už řemeslník zrušil. */
function attemptsCancelled(mixed $test): void
{
    Appointments::ok($test->first->cancel($test->first->tradesman(), $test->ids[0]));
    Appointments::ok($test->second->cancel($test->second->tradesman(), $test->ids[1]));
}

it('odmítnutí cesty pokus ze společného stropu nespotřebují: po třech u dvou zákazníků platné zrušení u třetího kartu založí', function (string $tool, Closure $input, Closure $prepare, array $refusals) {
    $prepare($this);
    Turns::drainEvents();
    $call = fn (string $name, string $id, array $in) => fn () => Reply::withToolCall($name, ['said' => 'napiš jim to', 'claims' => TradesmanTurns::saidClaims($this->first), ...$in], id: $id);
    $model = TradesmanTurns::ask($this->first, 'Zařiď to a napiš jim to.', [
        $call($tool, 'call_1', $input($this->first, $this->ids[0])),
        $call($tool, 'call_2', $input($this->second, $this->ids[1])),
        $call($tool, 'call_3', $input($this->first, $this->ids[0])),
        $call(CancelAppointmentTool::NAME, 'call_4', ['appointment_id' => $this->ids[2], 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.']),
        ReplyTurns::checkPasses(),
        Reply::withText('Dvěma to nejde, třetímu je to nachystané.'),
    ]);
    $results = ReplyTurns::results($model);
    Turns::drainEvents();

    expect(array_map(fn (array $result) => explode("\n\n", $result[0])[0], array_slice($results, 0, 3)))->toBe([$refusals[0], $refusals[1], $refusals[0]])
        ->and($results[3][1])->toBeFalse()
        ->and($results[3][0])->toStartWith(CancelAppointmentTool::READY)->not->toContain(DictationCheck::GAVE_UP)
        ->and(CompanyContext::run($this->first->company->id, fn () => Proposal::query()->where('type', 'approval')->count()))->toBe(1);
})->with([
    'zrušení' => [
        CancelAppointmentTool::NAME,
        fn (Appointments $of, string $appointment) => ['appointment_id' => $appointment, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.'],
        attemptsCancelled(...),
        array_fill(0, 2, sprintf(CancellableAppointment::ENDED, CancellableAppointment::ENDED_BECAUSE['cancelled'])),
    ],
    'přesun' => [
        RescheduleAppointmentTool::NAME,
        fn (Appointments $of, string $appointment) => ['appointment_id' => $appointment, 'parts' => [['date' => '2026-11-12', 'from_time' => '14:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'],
        attemptsBanned(...),
        [OfferAppointmentTool::NOT_RAISED.CustomerBans::REFUSED, OfferAppointmentTool::NOT_RAISED.CustomerBans::SILENT],
    ],
    'nabídka' => [
        OfferAppointmentTool::NAME,
        fn (Appointments $of) => ['job_id' => $of->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-12', 'from_time' => '13:00', 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?'],
        attemptsBanned(...),
        [OfferAppointmentTool::NOT_RAISED.CustomerBans::REFUSED, OfferAppointmentTool::NOT_RAISED.CustomerBans::SILENT],
    ],
]);
