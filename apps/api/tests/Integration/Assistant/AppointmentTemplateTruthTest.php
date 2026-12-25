<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;

/*
 * Šablona o termínu, kterou Bára posílá bez karty, musí platit sama (#56, review #2418 S1–S3): dokud ji viděl řemeslník,
 * zastavil by ji on. Skutečné výchozí dohody, tah Hlídače s fake modelem, skutečná fronta odchozích zpráv s hodinami
 * databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „ještě ověřuju“, lhůta úterý 18:00, okno firmy do 18:00 | zpráva bez slíbeného času |
 * | totéž, okno firmy do 20:00 | zpráva slibuje úterý 18:00 |
 * | termín domluvený, Bára ho pak zákazníkovi řekla v rozhovoru | potvrzení neodejde (`ALREADY`) |
 * | Bára řekla jen „podržím a ověřím“, termín se domluvil až potom | potvrzení odejde |
 * | „u termínů se zeptej“, karta s připomenutím čeká a termín skončí nebo se zruší | karta se stáhne, připomenutí dalšího termínu má novou |
 * | totéž, ale změní se jiný termín zákazníka | karta čeká dál |
 * | karta s připomínkou nepotvrzeného termínu a blíží se jeho lhůta (událost téhož termínu, zpráva platí dál) | karta čeká dál |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // Výchozí dohody dřív než změny: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-09 09:50');
    $this->scene = Appointments::scene();
    $this->agreed = QuoteFollowUps::defaults($this->scene->company);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah pošle šablonu `$template` k termínu `$appointment`; vrátí model. */
function truthThought(Appointments $scene, string $template, string $appointment): FakeModel
{
    WatcherThoughts::cue($scene);

    return WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_template'));
}

/** @return list<RoomMessage> zprávy ze šablony `$template` v místnosti zákazníka */
function truthSent(Appointments $scene, string $template): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === $template));
}

/** Bářina odpověď v rozhovoru, která nese termín `$appointment` tvrzením. */
function truthTold(Appointments $scene, string $appointment, string $text): void
{
    $room = WatcherThoughts::room($scene);
    $reply = ['text' => $text, 'claims' => [['kind' => 'appointment', 'appointment_id' => $appointment]]];
    // Karta je tu jen kvůli vazbě zprávy na návrh; tvrzení nese zpráva.
    $card = Proposals::approval($scene->company, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => $text], 'reply_to_input_id' => null]]);
    Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ApprovedReply($card, $reply, $scene->workerId), InitiatedBy::Tradesman));
}

/**
 * Domluva termínu `$appointment` na ose zpráv: události dává čas `now()` databáze, který zastavené hodiny testu
 * nesledují, takže by domluva ležela až po všech zprávách. V provozu jdou oba časy z týchž hodin.
 */
function truthAgreedAt(string $appointment, string $local): void
{
    $updated = DB::connection(Connections::OWNER)->update("update domain_events set occurred_at = ? where type = 'appointment.agreed' and aggregate_id = ?", [CarbonImmutable::parse($local, 'Europe/Prague')->toIso8601ZuluString(), $appointment]);
    expect($updated)->toBe(1);
}

/** @return list<ProposalStatus> stavy karet se šablonou `$template` (výchozí je připomenutí termínu), od nejstarší */
function truthReminderCards(Appointments $scene, string $template = TomorrowConfirmTemplate::NAME): array
{
    $cards = array_filter(Outbound::proposals($scene->company), fn (Proposal $card) => ($card->payload['command']['input']['reply']['template'] ?? null) === $template);

    return array_values(array_map(fn (Proposal $card) => $card->status, $cards));
}

/**
 * Řemeslník chce u termínů otázku a Bára mu připraví kartu s připomenutím úterního termínu; vrátí ID termínu.
 *
 * @param  array<string, string>  $agreed
 */
function truthReminderCard(Appointments $scene, array $agreed): string
{
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    Outbound::at('2026-11-09 10:01');
    QuoteFollowUps::agree($scene->company, $agreed, ['appointments' => 'ask']);
    Outbound::at('2026-11-09 10:02');
    truthThought($scene, TomorrowConfirmTemplate::NAME, $appointment);
    // Domluvu termínu log zpracuje až po kartě: platnou kartu nestáhne.
    Turns::drainEvents();
    expect(truthReminderCards($scene))->toBe([ProposalStatus::Pending]);
    Outbound::at('2026-11-09 10:10');

    return $appointment;
}

it('„ještě ověřuju“ slíbí lhůtu, jen když v ní smí odejít zpráva', function (?string $windowUntil, string $promise) {
    if ($windowUntil !== null) {
        Outbound::window($this->scene->company, array_fill(1, 7, [['08:00', $windowUntil]]), $this->scene->tradesman());
    }
    Outbound::at('2026-11-10 10:00');
    $appointment = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 14:00');

    truthThought($this->scene, StillConfirmingTemplate::NAME, $appointment);

    expect(Outbound::zulu($this->scene->load($appointment)->hold_expires_at))->toBe('2026-11-10 17:00')
        ->and(truthSent($this->scene, StillConfirmingTemplate::NAME))->toHaveCount(1)
        ->and(truthSent($this->scene, StillConfirmingTemplate::NAME)[0]->body)->toEndWith($promise);
})->with([
    'okno firmy končí ve chvíli lhůty' => [null, 'Ozvu se vám, jakmile to bude jisté.'],
    'okno firmy je ve lhůtě otevřené' => ['20:00', 'Ozvu se vám nejpozději v úterý 10. listopadu v 18:00.'],
]);

it('termín, který Bára zákazníkovi po domluvě řekla v rozhovoru, šablona znovu nepotvrzuje', function () {
    $appointment = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    truthAgreedAt($appointment, '2026-11-09 10:00');
    Outbound::at('2026-11-09 10:01');
    truthTold($this->scene, $appointment, 'Platí středa v 9:00.');
    Outbound::at('2026-11-09 11:00');

    $model = truthThought($this->scene, AppointmentConfirmedTemplate::NAME, $appointment);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(AppointmentConfirmedOffer::ALREADY, $appointment))
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(truthSent($this->scene, AppointmentConfirmedTemplate::NAME))->toBe([]);
});

it('„podržím a ověřím“ před domluvou potvrzení nezastaví', function () {
    $appointment = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 10:01');
    truthTold($this->scene, $appointment, 'Středu v 9:00 vám podržím a ověřím.');
    Outbound::at('2026-11-09 10:30');
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $appointment));
    truthAgreedAt($appointment, '2026-11-09 10:30');
    Outbound::at('2026-11-09 11:00');

    truthThought($this->scene, AppointmentConfirmedTemplate::NAME, $appointment);

    expect(truthSent($this->scene, AppointmentConfirmedTemplate::NAME))->toHaveCount(1);
});

it('karta s připomenutím termínu, který skončil nebo se zrušil, se stáhne a další termín dostane vlastní', function (Closure $meanwhile) {
    $appointment = truthReminderCard($this->scene, $this->agreed);
    $meanwhile($this->scene, $appointment);
    Turns::drainEvents();
    $withdrawn = truthReminderCards($this->scene);

    Outbound::at('2026-11-10 12:00');
    $next = $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
    Outbound::at('2026-11-11 10:00');
    truthThought($this->scene, TomorrowConfirmTemplate::NAME, $next);

    expect($withdrawn)->toBe([ProposalStatus::Withdrawn])
        ->and(truthReminderCards($this->scene))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(truthSent($this->scene, TomorrowConfirmTemplate::NAME))->toBe([]);
})->with([
    'skončil' => [function (Appointments $scene): void {
        Outbound::at('2026-11-10 11:00');
        Appointments::timers();
    }],
    'zrušil ho řemeslník' => [fn (Appointments $scene, string $appointment) => Appointments::ok($scene->cancel($scene->tradesman(), $appointment))],
]);

it('změna jiného termínu zákazníka platnou kartu s připomenutím nestáhne', function () {
    $other = $this->scene->agreed(Appointments::slot('2026-11-13 09:00'));
    truthReminderCard($this->scene, $this->agreed);

    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $other));
    Turns::drainEvents();

    expect(truthReminderCards($this->scene))->toBe([ProposalStatus::Pending]);
});

it('událost termínu, po které zpráva na kartě platí dál, kartu nestáhne', function () {
    $appointment = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-09 10:01');
    QuoteFollowUps::agree($this->scene->company, $this->agreed, ['appointments' => 'ask']);
    Outbound::at('2026-11-10 08:30');
    truthThought($this->scene, ReminderTemplate::NAME, $appointment);
    Turns::drainEvents();

    Outbound::at('2026-11-10 09:01');
    Appointments::timers();
    Turns::drainEvents();

    expect(array_column($this->scene->events('appointment.hold_expiring'), 'aggregate_id'))->toBe([$appointment])
        ->and(truthReminderCards($this->scene, ReminderTemplate::NAME))->toBe([ProposalStatus::Pending]);
});
