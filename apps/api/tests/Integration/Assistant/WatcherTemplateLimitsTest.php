<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\UnheardConfirmations;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Šablona z myšlení přes skutečné odchozí zprávy (#227 část 1/2, #36): zprávu parťák zahajuje sám, proto ji drží
 * strop zahájených zpráv a tiché hodiny jako každou jinou zahajovanou zprávu. Šev 3 s fake modelem nad podnětem
 * místnosti, odchozí zprávy jsou fronta s plánovačem a hodinami databáze. Potvrzení přijetí jde jen tam, kde
 * u řemeslníka čeká otázka (review #1261 S3), proto ji testy zakládají předem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník dnes dostal 3 zahájené zprávy, myšlení pošle šablonu | zpráva se stáhne (`initiated_limit`), řemeslník dostane otázku |
 * | myšlení pošle šablonu ve 20:00 | zpráva čeká ve frontě na okno firmy |
 * | stejná šablona témuž zákazníkovi podruhé téhož dne | odmítnuto (`SAME_TODAY`) |
 * | druhý den znovu potvrzení přijetí téže zprávy, i vráceného řemeslníkem | odmítnuto (`NOTHING_TO_CONFIRM`) |
 * | zákazník má z dřívějška slib předání, karta čeká a napsal znovu | odmítnuto (`NOTHING_TO_CONFIRM`) |
 * | totéž a v místnosti je termín, o kterém zákazník neví (#793) | odmítnuto, výjimka je jen pro tah se zákazníkem (review #1261 S1) |
 * | myšlení připomene termín, o kterém zákazník neví | pojistka #793 čas znovu nepošle (review #1261 L3) |
 * | připomenutí čeká na ráno a řemeslník termín zruší | zpráva se stáhne (`appointment_not_agreed`) |
 * | potvrzení čeká na ráno a řemeslník zapne „mluvím jen já“ | zpráva se stáhne (`silent_mode`) |
 * | zákazník se zákazem kontaktu | pojistka myšlení šablonu odmítne předem (`REFUSED`, #1281), tah pokračuje, zákazníkovi nic |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    // Člen přidaný po startu konzumentů pošle joby na rod účtu a pády jména; předmětem tu nejsou.
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností `$room` s odpověďmi `$replies`; vrátí model tahu. */
function limitThought(Company $company, string $room, Reply ...$replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** Myslící tah, který zákazníkovi potvrdí přijetí zprávy a pak odpoví `$after`; vrátí model tahu. */
function receiptThought(Company $company, string $room, Reply ...$after): FakeModel
{
    return limitThought($company, $room, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], id: 'call_receipt'), ...$after);
}

/** Zákazník z SMS, u jehož zprávy čeká otázka řemeslníkovi. @return array{room: string, input: string, person: string} */
function awaitedCustomer(Company $company): array
{
    $customer = Outbound::customer($company, 'sms');
    Proposals::question($company, $customer['room']);

    return $customer;
}

function templateMessage(Company $company, string $room, string $template): RoomMessage
{
    $messages = array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === $template));
    expect($messages)->toHaveCount(1);

    return $messages[0];
}

/** @return list<AssistantDecision> */
function receiptDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

it('čtvrtá zahájená zpráva dne: šablona z myšlení se stáhne a řemeslník dostane otázku ke stropu', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = awaitedCustomer($company);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    receiptThought($company, $customer['room']);
    $queued = templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME);
    Outbound::dispatch('2026-11-09 10:05');
    app(EventConsumers::class)->run();
    $limit = array_values(array_filter(Outbound::proposals($company), fn ($proposal) => ($proposal->payload['kind'] ?? null) === 'initiated_limit'));

    expect($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and(Outbound::message($company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')
        ->and($limit)->toHaveCount(1)
        ->and($limit[0]->payload['withdrawal']['message_id'])->toBe($queued->id)
        ->and(receiptDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('šablona z myšlení ve 20:00: zpráva čeká ve frontě na okno firmy', function () {
    $company = Companies::create('Hájek podlahy');
    $evening = Outbound::at('2026-11-09 20:00');
    $customer = awaitedCustomer($company);

    receiptThought($company, $customer['room']);
    $queued = templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME);

    expect($queued->status)->toBe(OutboundStatus::Queued)
        ->and($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($queued->held_until?->greaterThan($evening))->toBeTrue()
        ->and(receiptDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('stejná šablona podruhé téhož dne neodejde; druhý den potvrzení téže zprávy taky ne', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = awaitedCustomer($company);

    receiptThought($company, $customer['room']);
    Outbound::dispatch('2026-11-09 10:05');
    $again = receiptThought($company, $customer['room'], ReplyTurns::silent());
    Outbound::at('2026-11-10 10:00');
    $nextDay = receiptThought($company, $customer['room'], ReplyTurns::silent());

    expect(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(TemplateGuards::SAME_TODAY, ReceiptConfirmationTemplate::NAME))
        ->and(ReplyTurns::results($nextDay)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME)->initiated_by)->toBe(InitiatedBy::Assistant);
});

it('potvrzení, které řemeslník vrátil: druhý den ho myšlení k téže zprávě nepošle', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = awaitedCustomer($company);

    receiptThought($company, $customer['room']);
    expect(Outbound::undo($company, templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME)->id)->ok())->toBeTrue();
    Outbound::at('2026-11-10 10:00');
    $nextDay = receiptThought($company, $customer['room'], ReplyTurns::silent());

    expect(ReplyTurns::results($nextDay)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME)->status)->toBe(OutboundStatus::Undone);
});

it('zákazník má z dřívějška slib předání a karta čeká: na další jeho zprávu myšlení slib nezopakuje', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = awaitedCustomer($company);
    expect(Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input'])->ok())->toBeTrue();
    Outbound::write($company, $customer, 'sms');

    $model = receiptThought($company, $customer['room'], ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(array_filter(Outbound::outgoing($company, $customer['room']), fn (RoomMessage $message) => $message->template === ReceiptConfirmationTemplate::NAME))->toBe([]);
});

/**
 * Domluvený termín, jehož potvrzení stáhla zákazníkova zpráva (#793): zákazník termín neslyšel a po zprávě parťáka mu
 * ho řekne pojistka. Vrátí scénu, termín, místnost a první zprávu zákazníka.
 *
 * @return array{Appointments, string, string, string}
 */
function unheardScene(): array
{
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-12 11:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    $input = (string) Rooms::sms($scene->company, '777123456', 'Ještě dotaz.')->messageId;
    $startsAt = CompanyContext::run($scene->company->id, fn () => Appointment::query()->findOrFail($appointment)->startsAt());
    $confirmation = Outbound::send($scene->company, $room, app(MessageTemplates::class)->render(AppointmentConfirmedTemplate::NAME, AppointmentTime::in($scene->company->timezone, $startsAt)), InitiatedBy::Assistant, key: ConfirmationKey::of($appointment));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', Outbound::queued($scene->company, $confirmation)->id)->update(['status' => 'withdrawn', 'status_reason' => 'customer_wrote']);
    Outbound::at('2026-11-09 10:01');
    Rooms::sms($scene->company, '777123456', 'A ještě jedna věc.');
    expect(CompanyContext::run($scene->company->id, fn () => app(UnheardConfirmations::class)->appointments($room)))->toHaveCount(1);

    return [$scene, $appointment, $room, $input];
}

it('nepotvrzený termín v místnosti nepřebije slib předání s čekající kartou: myšlení potvrzení nepošle (review #1261 S1)', function () {
    [$scene, , $room, $input] = unheardScene();
    Proposals::question($scene->company, $room);
    expect(Outbound::send($scene->company, $room, new HandoffTemplate, InitiatedBy::Reply, $input)->ok())->toBeTrue();

    $model = receiptThought($scene->company, $room, ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->template === ReceiptConfirmationTemplate::NAME))->toBe([]);
});

it('připomenutí termínu, který zákazník neslyšel: pojistka #793 po něm čas znovu nepošle (review #1261 L3)', function () {
    app(EventConsumers::class)->run();
    [$scene, $appointment, $room] = unheardScene();

    limitThought($scene->company, $room, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder'));
    app(EventConsumers::class)->run();

    expect(array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($scene->company, $room)))->toBe([AppointmentConfirmedTemplate::NAME, TomorrowConfirmTemplate::NAME])
        ->and(CompanyContext::run($scene->company->id, fn () => app(UnheardConfirmations::class)->appointments($room)))->toBe([]);
});

it('připomenutí čeká na ráno a řemeslník termín zruší: ráno se stáhne a zákazník čas, který neplatí, nedostane', function () {
    Outbound::at('2026-11-09 21:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));

    limitThought($scene->company, $room, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder'));
    $queued = templateMessage($scene->company, $room, TomorrowConfirmTemplate::NAME);
    Outbound::at('2026-11-09 21:30');
    Appointments::ok($scene->cancel($scene->tradesman(), $appointment));
    Outbound::dispatch('2026-11-10 09:00');

    expect(AppointmentMessageKey::appointmentId((string) $queued->idempotency_key))->toBe(Str::lower($appointment))
        ->and($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_agreed');
});

it('potvrzení čeká na ráno a řemeslník zapne „mluvím jen já“: ráno se stáhne', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 21:00');
    $customer = awaitedCustomer($company);

    receiptThought($company, $customer['room']);
    $queued = templateMessage($company, $customer['room'], ReceiptConfirmationTemplate::NAME);
    Outbound::silent($company, $customer['person']);
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->allowed_when_silent)->toBeFalse()
        ->and(Outbound::message($company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::SILENT_MODE);
});

it('zákazník se zákazem kontaktu: pojistka myšlení šablonu odmítne, tah pokračuje a zákazník nic nedostane', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    expect(CompanyActions::run($scene->company, new SetContactRefusal($scene->customerId, true))->ok())->toBeTrue();

    $model = limitThought($scene->company, $room, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder'), ReplyTurns::silent());

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TemplateGuards::REFUSED)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Outbound::outgoing($scene->company, $room))->toBe([])
        ->and(receiptDecisions($scene->company)[0]->kind)->toBe(DecisionKind::Silent);
});
