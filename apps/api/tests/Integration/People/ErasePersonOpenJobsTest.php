<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Výmaz zákazníka s otevřenou zakázkou (#296, díl B3; zakladatel 22. 12. 2026: „Říct předem a uzavřít (Doporučeno)“).
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Co zákazník má | Po výmazu |
 * |---|---|
 * | poptávka, nabídnutá zakázka | ztracená, důvod `other` |
 * | domluvená, rozpracovaná zakázka | zrušená, důvod `other` |
 * | dokončená nebo dřív uzavřená zakázka | stav i důvod beze změny |
 * | budoucí domluvený termín | zrušený |
 * | termín čekající na zákazníka nebo na řemeslníka, i přesun a termín, jehož čas uplynul | uvolněný |
 * | vícedenní práce, která začala a má další den před sebou | zrušená celá |
 * | domluvený termín, jehož poslední část už začala | beze změny |
 * | čekající otázka řemeslníkovi k termínu z tahu zákazníka | stažená, zákazník se nic nedozví |
 * | odkaz na nabídku, který čeká na ráno | stažený, ráno neodejde |
 * | odeslaná nabídka, i u zrušené zakázky | odmítnutá; koncept zůstane |
 * | zakázka, kde je jen kontaktní osobou, a její termín | beze změny |
 * | znovuotevření uzavřené zakázky a odeslání konceptu nabídky, i k dokončené | `person_erased` |
 * | zpráva zákazníkovi, karta, otázka, oznámení, zamyšlení Hlídače | nevznikne žádné, ani později z časovačů |
 */
uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
});

function eraseSceneCustomer(Appointments $scene, ?Actor $actor = null): void
{
    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $actor ?? $scene->tradesman());

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data['erased'])->toBeTrue();
}

function moveErasureJob(Appointments $scene, string $jobId, JobStatus $status, ?CloseReason $reason = null): void
{
    $result = Jobs::asTradesman($scene->company, new OverrideJobStatus($jobId, $status, Jobs::load($scene->company, $jobId)->version, $reason));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

function draftErasureQuote(Appointments $scene, string $jobId): string
{
    return CompanyActions::string(CompanyActions::run($scene->company, new CreateQuote($jobId, Quotes::content()))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
}

/** Domluvená práce na dva dny: úterý 10. 11. 8:00 a čtvrtek 12. 11. 8:00. */
function agreedErasureWork(Appointments $scene): string
{
    $id = Appointments::id($scene->hold($scene->tradesman(), [Appointments::slot('2026-11-10 08:00'), Appointments::slot('2026-11-12 08:00')], AppointmentKind::Work));
    Appointments::ok($scene->confirm($scene->customer(), $id));

    return $id;
}

function sentErasureQuote(Appointments $scene, string $jobId): string
{
    $id = draftErasureQuote($scene, $jobId);
    $result = Quotes::run($scene->company, SendQuote::direct($id, Quotes::load($scene->company, $id)->version));

    return $result->ok() ? $id : throw new UnexpectedValueException((string) $result->reason);
}

/** @return array{AppointmentState, EndReason|null} */
function appointmentEnd(Appointments $scene, string $id): array
{
    $appointment = $scene->load($id);

    return [$appointment->state, $appointment->end_reason];
}

function runErasureConsumers(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

/** @return array{messages: int, proposals: int, turns: int} co se dostalo k zákazníkovi, k řemeslníkovi a k myšlení */
function erasureNoise(Appointments $scene): array
{
    return [
        'messages' => CompanyActions::count($scene->company, 'room_messages'),
        'proposals' => CompanyActions::count($scene->company, 'proposals'),
        'turns' => Queue::pushed(RunAssistantTurn::class)->count(),
    ];
}

it('otevřenou zakázku výmaz uzavře podle stavu, uzavřenou nechá', function (JobStatus $status, ?CloseReason $reason, JobStatus $after, ?CloseReason $afterReason) {
    $scene = Appointments::scene();
    if ($status !== JobStatus::Enquiry) {
        moveErasureJob($scene, $scene->jobId, $status, $reason);
    }
    $version = Jobs::load($scene->company, $scene->jobId)->version;

    eraseSceneCustomer($scene);

    expect(Jobs::load($scene->company, $scene->jobId)->only(['status', 'close_reason', 'close_note', 'status_overridden', 'version', 'title']))->toBe([
        'status' => $after, 'close_reason' => $afterReason, 'close_note' => null,
        'status_overridden' => $status !== JobStatus::Enquiry && $status === $after, 'version' => $version + 1, 'title' => 'Zakázka',
    ]);
})->with([
    'poptávka' => [JobStatus::Enquiry, null, JobStatus::Lost, CloseReason::Other],
    'nabídnutá' => [JobStatus::Quoted, null, JobStatus::Lost, CloseReason::Other],
    'domluvená' => [JobStatus::Agreed, null, JobStatus::Cancelled, CloseReason::Other],
    'rozpracovaná' => [JobStatus::InProgress, null, JobStatus::Cancelled, CloseReason::Other],
    'dokončená' => [JobStatus::Completed, null, JobStatus::Completed, null],
    'ztracená kvůli ceně' => [JobStatus::Lost, CloseReason::Price, JobStatus::Lost, CloseReason::Price],
]);

it('budoucí termíny zruší a čekající uvolní, začatý nechá', function (Closure $actor) {
    $scene = Appointments::scene();
    $started = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $lapsed = $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 08:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
    $reschedule = Appointments::id($scene->propose($scene->tradesman(), $agreed, Appointments::slot('2026-11-13 09:00')));
    $request = $scene->held($scene->customer(), Appointments::slot('2026-11-16 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 09:30'));

    eraseSceneCustomer($scene, $actor($scene));

    expect(appointmentEnd($scene, $started))->toBe([AppointmentState::Agreed, null])
        ->and(appointmentEnd($scene, $lapsed))->toBe([AppointmentState::Released, EndReason::Released])
        ->and(appointmentEnd($scene, $agreed))->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and(appointmentEnd($scene, $reschedule))->toBe([AppointmentState::Released, EndReason::Released])
        ->and(appointmentEnd($scene, $request))->toBe([AppointmentState::Released, EndReason::Declined]);
})->with('kdo maže');

dataset('kdo maže', [
    'řemeslník' => [fn (Appointments $scene) => $scene->tradesman()],
    'systém' => [fn (Appointments $scene) => $scene->system()],
]);

it('vícedenní práci, která má další den před sebou, zruší celou; po začátku posledního dne ji nechá', function (string $now, array $end) {
    $scene = Appointments::scene();
    $work = agreedErasureWork($scene);
    $this->travelTo(Appointments::at($now));

    eraseSceneCustomer($scene);

    expect(appointmentEnd($scene, $work))->toBe($end);
})->with([
    'mezi dny' => ['2026-11-11 10:00', [AppointmentState::Cancelled, EndReason::Cancelled]],
    'těsně před posledním dnem' => ['2026-11-12 07:59', [AppointmentState::Cancelled, EndReason::Cancelled]],
    'poslední den začal' => ['2026-11-12 08:00', [AppointmentState::Agreed, null]],
    'po posledním dni' => ['2026-11-13 10:00', [AppointmentState::Agreed, null]],
]);

it('zakázka, kde je vymazaný jen kontaktní osobou, i cizí termín zůstanou', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    expect(Jobs::asTradesman($scene->company, new AddJobContact($other->jobId, $scene->customerId))->ok())->toBeTrue();
    $theirs = $other->agreed(Appointments::slot('2026-11-12 09:00'));
    $quote = sentErasureQuote($scene, $other->jobId);
    $before = Jobs::load($scene->company, $other->jobId)->only(['status', 'version', 'title']);

    eraseSceneCustomer($scene);

    expect(appointmentEnd($scene, $theirs))->toBe([AppointmentState::Agreed, null])
        ->and(Quotes::load($scene->company, $quote)->state)->toBe(Quote::SENT)
        ->and(Jobs::load($scene->company, $other->jobId)->only(['status', 'version', 'title']))->toBe($before);
});

it('odeslanou nabídku odmítne i u zrušené zakázky, koncept nechá', function (JobStatus $status) {
    $scene = Appointments::scene();
    $sent = sentErasureQuote($scene, $scene->jobId);
    $draft = draftErasureQuote($scene, $scene->jobId);
    if ($status !== JobStatus::Quoted) {
        moveErasureJob($scene, $scene->jobId, $status);
    }

    eraseSceneCustomer($scene);

    expect(Quotes::load($scene->company, $sent)->state)->toBe(Quote::DECLINED)
        ->and(Quotes::load($scene->company, $draft)->state)->toBe(Quote::DRAFT)
        ->and(CompanyActions::events($scene->company, 'quote.declined'))->toHaveCount(1);
})->with(['nabídnutá' => JobStatus::Quoted, 'domluvená' => JobStatus::Agreed, 'dokončená' => JobStatus::Completed]);

it('zákazník nedostane žádnou zprávu a řemeslník žádnou kartu ani zamyšlení, ani později', function (Closure $actor) {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
    $scene->propose($scene->tradesman(), $agreed, Appointments::slot('2026-11-13 09:00'));
    $work = agreedErasureWork($scene);
    $request = $scene->held($scene->customer(), Appointments::slot('2026-11-16 09:00'));
    sentErasureQuote($scene, $scene->jobId);
    $this->travelTo(Appointments::at('2026-11-10 09:30'));
    // Kurzory konzumentů, které začínají až od teď, vzniknou před otázkou z tahu zákazníka.
    runErasureConsumers();
    $turn = Turns::finished($scene->company, AssistantMode::Customer, Proposals::room($scene->company));
    $question = Proposals::id(Proposals::send($scene->company, Proposals::make('question', ['kind' => 'appointment_request', 'appointment_id' => $request, 'version' => $scene->load($request)->version], $request, subjectType: 'appointment', turnId: $turn)));
    runErasureConsumers();
    $before = erasureNoise($scene);
    $cues = CompanyContext::run($scene->company->id, fn () => AssistantCue::query()->pluck('id')->all());

    eraseSceneCustomer($scene, $actor($scene));
    runErasureConsumers();
    foreach (['2026-11-10 12:00', '2026-11-12 08:00', '2026-11-18 12:00'] as $later) {
        $this->travelTo(Appointments::at($later));
        Appointments::timers();
        runErasureConsumers();
    }

    $new = CompanyContext::run($scene->company->id, fn () => AssistantCue::query()->whereNotIn('id', $cues)->where('subject_type', '!=', 'company')->get());
    expect(erasureNoise($scene))->toBe($before)
        ->and(appointmentEnd($scene, $work)[0])->toBe(AppointmentState::Cancelled)
        ->and(Proposals::load($scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($new)->not->toBeEmpty()
        ->and($new->map(fn (AssistantCue $cue) => [$cue->status, $cue->drop_reason])->unique()->values()->all())->toBe([[CueStatus::Dropped, CueDropReason::SubjectClosed]]);
})->with('kdo maže');

it('uzavřenou zakázku vymazaného znovu neotevře řemeslník a koncept nabídky k ní neodejde', function (JobStatus $before, JobStatus $after) {
    $scene = Appointments::scene();
    $draft = draftErasureQuote($scene, $scene->jobId);
    if ($before !== JobStatus::Enquiry) {
        moveErasureJob($scene, $scene->jobId, $before);
    }
    eraseSceneCustomer($scene);
    $job = Jobs::load($scene->company, $scene->jobId);

    $reopened = Jobs::asTradesman($scene->company, new OverrideJobStatus($job->id, JobStatus::Enquiry, $job->version));
    $sent = Quotes::run($scene->company, SendQuote::direct($draft, Quotes::load($scene->company, $draft)->version));

    expect($reopened->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and($sent->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(Quotes::load($scene->company, $draft)->state)->toBe(Quote::DRAFT)
        ->and(Jobs::load($scene->company, $job->id)->only(['status', 'version']))->toBe(['status' => $after, 'version' => $job->version]);
})->with([
    'ztracená' => [JobStatus::Enquiry, JobStatus::Lost],
    'zrušená' => [JobStatus::Agreed, JobStatus::Cancelled],
    'dokončená' => [JobStatus::Completed, JobStatus::Completed],
]);

it('odkaz na nabídku, který čeká na ráno, výmaz stáhne', function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    InvoiceMessages::realOutbound();
    $scene = Appointments::scene();
    $quote = Quotes::load($scene->company, draftErasureQuote($scene, $scene->jobId));
    Outbound::at('2026-11-09 22:30');
    $input = CompanyContext::run($scene->company->id, fn () => ['quote_id' => $quote->id, 'expected_version' => $quote->version, ...app(QuoteSentMessage::class)->input($quote)]);
    $card = Proposals::id(Proposals::raise($scene->company, 'approval', ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input]], $scene->jobId, subjectType: 'job'));
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature(Proposals::load($scene->company, $card)->payload_hash, Quotes::SIGNED));
    runErasureConsumers();
    [$queued] = InvoiceMessages::sent($scene->company);

    eraseSceneCustomer($scene);
    runErasureConsumers();
    Outbound::dispatch('2026-11-10 08:00');

    expect(InvoiceMessages::sent($scene->company))->toHaveCount(1)
        ->and(Outbound::message($scene->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Quotes::load($scene->company, $quote->id)->state)->toBe(Quote::DECLINED);
});

it('nad dokončenou zakázkou vymazaného se Bára nezamýšlí', function () {
    $scene = Appointments::scene();
    moveErasureJob($scene, $scene->jobId, JobStatus::Completed);
    eraseSceneCustomer($scene);

    $cue = CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

    expect($cue->data['wake'])->toBeFalse()
        ->and(CompanyContext::run($scene->company->id, fn () => AssistantCue::query()->findOrFail($cue->data['cue_id'])->drop_reason))->toBe(CueDropReason::SubjectClosed);
});
