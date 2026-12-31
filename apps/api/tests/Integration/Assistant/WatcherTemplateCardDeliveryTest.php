<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\WatcherDelivery;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Zpráva ze schválené karty se šablonou z myšlení (#227 část 2c, review #1314) odejde se stejným klíčem a platností
 * jako při provedení, takže ji přeověření před odesláním zastaví stejně; jedna karta nebo zpráva na šablonu a den.
 * Šev 3 s fake modelem nad podnětem, skutečná fronta odchozích zpráv s plánovačem a hodinami databáze; bez povolené
 * oblasti (`GrantedAreas`) vznikne ze slibující šablony karta.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | potvrzení termínu schválené v noci s „Ráno v …“, ráno je termín zrušený | zpráva s ID termínu v klíči se stáhne (`appointment_not_agreed`) |
 * | potvrzení schválené ve 21:00, když už dnes odešly tři zahájené zprávy | odejde hned s pozdravem, bez „Poslat i tak?“ (zakladatel 23. 12. 2026) |
 * | schválené v noci s „Ráno v …“, zákazník mezitím napíše / řekne „nepište mi“ | ráno odejde / stáhne se (`contact_refused`) |
 * | zákazník má slib předání a zeptal se znovu, řemeslník schválí potvrzení termínu | otázka zůstane nezodpovězená; vyřídí ji až zpráva řemeslníka |
 * | „ozvu se do …“ schválené v noci, ráno je po lhůtě | zpráva nese lhůtu šablony a stáhne se (`past_valid_until`) |
 * | potvrzení termínu z karty odešlo, druhý den myšlení potvrzení nabídne znovu | odmítnuto (`ALREADY`), klíč termín nese |
 * | na šablonu čeká karta, další tah téhož zákazníka ji zavolá znovu | odmítnuto (`CARD_WAITS`), karta jedna |
 * | po kartě v témž tahu druhé volání | „čeká karta“ (`ALREADY_CARD`), ne „odešlo“; `sent()` kartu nepočítá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností zákazníka scény, který zavolá šablonu `$template` k termínu `$appointment`; vrátí model. */
function deliveryThought(Appointments $scene, string $template, string $appointment): FakeModel
{
    $company = $scene->company;
    CompanyActions::run($company, new RecordCue('room', deliveryRoom($scene), CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_card'), ReplyTurns::silent()]);
    Turns::run($company, deliveryRoom($scene), AssistantMode::Watcher);

    return $model;
}

function deliveryRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
}

/** @return list<Proposal> karty z myšlení */
function deliveryCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());
}

/** Schválí jedinou kartu z myšlení, s `$morning` volbou „Ráno v …“, a vrátí zprávu, kterou zařadila. */
function deliveryApproved(Appointments $scene, string $template, bool $morning = false): RoomMessage
{
    [$card] = deliveryCards($scene->company);
    Proposals::answer($scene->company, Proposals::tradesman($scene->company), $card->id, SendAt::chosen($scene->company, $card->id, $morning));
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
    $messages = array_values(array_filter(Outbound::outgoing($scene->company, deliveryRoom($scene)), fn (RoomMessage $message) => $message->template === $template && $message->proposal_id === $card->id));
    expect($messages)->toHaveCount(1);

    return $messages[0];
}

it('potvrzení termínu ze schválené karty čeká na ráno a termín se zruší: zpráva se stáhne', function () {
    Outbound::at('2026-11-09 21:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);

    $queued = deliveryApproved($scene, AppointmentConfirmedTemplate::NAME, morning: true);
    Outbound::at('2026-11-09 21:30');
    Appointments::ok($scene->cancel($scene->tradesman(), $appointment));
    Outbound::dispatch('2026-11-10 09:00');

    expect(AppointmentMessageKey::appointmentId((string) $queued->idempotency_key))->toBe(Str::lower($appointment))
        ->and($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_agreed');
});

it('schválená šablona odejde hned jako zpráva z rozhovoru: i ve 21:00 a po třech zahájených zprávách, s pozdravem a bez druhé otázky', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    foreach (range(1, 3) as $ignored) {
        Outbound::send($scene->company, deliveryRoom($scene), new ReminderTemplate, InitiatedBy::Assistant);
    }
    // Převzetí po jedné: další zpráva čeká, dokud se rozhoduje o oznámení AI v první.
    foreach (['10:05', '10:06', '10:07'] as $time) {
        Outbound::dispatch("2026-11-09 {$time}");
    }
    Outbound::at('2026-11-09 21:00');
    deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);

    $queued = deliveryApproved($scene, AppointmentConfirmedTemplate::NAME);
    Outbound::dispatch('2026-11-09 21:05');
    app(EventConsumers::class)->run();
    $sent = Outbound::message($scene->company, $queued->id);

    expect($queued->held_until)->toBeNull()
        ->and($sent)->status->toBe(OutboundStatus::Sent)->initiated_by->toBe(InitiatedBy::Tradesman)->author_kind->toBe(AuthorKind::Assistant)
        ->and($sent->body)->toBe('Dobrý den. '.$queued->body)
        ->and(array_filter(Outbound::proposals($scene->company), fn (Proposal $card) => ($card->payload['kind'] ?? null) === 'initiated_limit'))->toBe([]);
});

it('schválená šablona s „Ráno v …“: zpráva zákazníka ji nezastaví, jeho zákaz kontaktu ano', function (Closure $meanwhile, OutboundStatus $status, ?string $reason) {
    Outbound::at('2026-11-09 21:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);

    $queued = deliveryApproved($scene, AppointmentConfirmedTemplate::NAME, morning: true);
    Outbound::at('2026-11-09 21:30');
    $meanwhile($scene);
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe($status)->status_reason->toBe($reason);
})->with([
    'zákazník napsal' => [fn (Appointments $scene) => Outbound::write($scene->company, ['room' => deliveryRoom($scene), 'input' => '', 'person' => $scene->customerId]), OutboundStatus::Sent, null],
    'zákaz kontaktu' => [fn (Appointments $scene) => CompanyActions::run($scene->company, new SetContactRefusal($scene->customerId, true)), OutboundStatus::Withdrawn, 'contact_refused'],
]);

it('schválená šablona zákazníkovi na otázku neodpovídá: otázka čeká dál, dokud nenapíše řemeslník', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $room = deliveryRoom($scene);
    $first = (string) Rooms::sms($scene->company, '777123456', 'Kolik stojí lišta?')->messageId;
    Outbound::send($scene->company, $room, new HandoffTemplate, InitiatedBy::Handoff, $first);
    Outbound::dispatch('2026-11-09 10:05');
    $question = (string) Rooms::sms($scene->company, '777123456', 'A vezmete ji s sebou?')->messageId;
    // Co o jeho otázce říkají čtyři místa, která ji mohou zavřít.
    $state = fn (): array => CompanyContext::run($scene->company->id, fn (): array => [
        'responded' => app(RoomResponses::class)->respondedTo($room, $question),
        'promise_waits' => app(RoomResponses::class)->awaitsAnswerAfter($room, HandoffTemplate::NAME, $question),
        'tradesman_wrote' => app(RoomResponses::class)->tradesmanWroteAfter($room, $question),
        'unanswered' => in_array($question, app(RoomTimeline::class)->assignmentSummary($room)['unanswered_ids'], true),
    ]);
    Outbound::at('2026-11-09 10:10');
    deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);
    $approved = deliveryApproved($scene, AppointmentConfirmedTemplate::NAME);
    Outbound::dispatch('2026-11-09 10:15');

    expect(Outbound::message($scene->company, $approved->id))->status->toBe(OutboundStatus::Sent)->reply_to_id->toBe($question)
        ->and($state())->toBe(['responded' => false, 'promise_waits' => true, 'tradesman_wrote' => false, 'unanswered' => true]);

    expect(app(TradesmanMessages::class)->write($scene->tradesman(), $room, 'Vezmu ji s sebou.', null, 'test:own')->ok())->toBeTrue();
    Outbound::dispatch('2026-11-09 10:20');

    expect($state())->toBe(['responded' => true, 'promise_waits' => false, 'tradesman_wrote' => true, 'unanswered' => false]);
});

it('„ozvu se do …“ ze schválené karty po lhůtě, kterou slibuje, neodejde', function () {
    Outbound::at('2026-11-09 21:00');
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, StillConfirmingTemplate::NAME, $appointment);

    $queued = deliveryApproved($scene, StillConfirmingTemplate::NAME);
    $deadline = $scene->load($appointment)->hold_expires_at;
    $after = max($queued->held_until ?? $deadline, $deadline)->addMinute();
    Outbound::dispatch($after->setTimezone('Europe/Prague')->format('Y-m-d H:i'));

    expect($queued->valid_until?->equalTo($deadline))->toBeTrue()
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::PAST_VALID_UNTIL);
});

it('potvrzení termínu z karty odešlo: druhý den ho myšlení k témuž termínu znovu nenabídne', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);
    deliveryApproved($scene, AppointmentConfirmedTemplate::NAME);

    Outbound::dispatch('2026-11-09 10:05');
    Outbound::at('2026-11-10 10:00');
    $model = deliveryThought($scene, AppointmentConfirmedTemplate::NAME, $appointment);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(AppointmentConfirmedOffer::ALREADY, $appointment))
        ->and(deliveryCards($scene->company))->toHaveCount(1);
});

it('na šablonu čeká karta: další tah téhož zákazníka druhou kartu nezaloží', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, StillConfirmingTemplate::NAME, $appointment);

    Outbound::at('2026-11-09 12:00');
    $model = deliveryThought($scene, StillConfirmingTemplate::NAME, $appointment);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::CARD_WAITS, StillConfirmingTemplate::NAME))
        ->and(deliveryCards($scene->company))->toHaveCount(1)
        ->and(Outbound::outgoing($scene->company, deliveryRoom($scene)))->toBe([]);
});

it('po kartě v témž tahu: druhé volání ví, že čeká karta, a tah kartu nevydává za odeslanou zprávu', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    deliveryThought($scene, StillConfirmingTemplate::NAME, $appointment);
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    $call = new ToolCall('call_again', SendCustomerTemplateTool::NAME, json_encode(['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], JSON_THROW_ON_ERROR));
    $run = new ToolRun($turn, TurnKey::call($turn->id, 9, 0), Actor::assistant($scene->company->id));

    expect(app(SendCustomerTemplateTool::class)->run($call, $run)->text)->toBe(SendCustomerTemplateTool::ALREADY_CARD)
        ->and(app(SendCustomerTemplateTool::class)->defer($call, $run))->text->toBe(SendCustomerTemplateTool::ALREADY_CARD)
        ->and(app(WatcherDelivery::class)->sent($turn))->toBeFalse();
});
