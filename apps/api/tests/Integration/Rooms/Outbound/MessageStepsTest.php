<?php

use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Consumers\RecordMessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zprávy parťáka v deníku (ADR 0033; rozhodnutí zakladatele 3. 11. 2026, bod 6: „zůstane stopa
 * v deníku“, a 10. 11. 2026 v #291: „Zapsat do rozhovoru“). Kroky zapisuje konzument logu nad
 * `room.message_queued` a `room.message_status_changed`, ne dispečer po commitu: pád workeru mezi
 * změnou stavu a krokem stopu neztratí. Konzument vidí jen commitnuté události, proto bez obalující
 * transakce.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function recordMessageSteps(): void
{
    app(EventConsumers::class)->run();
}

/**
 * Záznamy rozhovoru uživatele `$userId` ve firmě `$company` (druh a krok).
 *
 * @return list<array{kind: string, step_id: string|null}>
 */
function messageStepEntries(Company $company, string $userId): array
{
    return CompanyContext::run($company->id, fn () => UserContext::run($userId, fn () => array_values(ConversationEntry::query()
        ->where('user_id', $userId)->orderBy('seq')->get()->map(fn (ConversationEntry $entry) => ['kind' => $entry->kind, 'step_id' => $entry->step_id])->all())));
}

it('zpráva držená tichými hodinami, zákazník mezitím napsal: krok zprávy dostane stav stažení s důvodem, i když dispečer po stažení spadl; druhý krok „zahodil“ nevznikne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2026-11-03 21:00');
    Rooms::sms($a, '+420731000111', 'Už jsem to vyřešil.');

    // Dispečer zprávu stáhne a „spadne“: kroky sám nepíše, další průchod zprávu jen přeskočí.
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');
    $before = Outbound::steps($a);
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($before)->toBe([])
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(array_map(fn (AssistantStep $step) => $step->kind, $steps))->toBe([StepKind::Did])
        ->and($steps[0]->result)->toEqual([
            'message_id' => $message->id, 'room_id' => $customer['room'], 'initiated_by' => 'assistant',
            'status' => 'withdrawn', 'status_reason' => 'customer_wrote',
        ]);
});

it('přeověření z jiného modulu zprávu zastaví: krok zprávy nese jeho důvod', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);
    PaidRecheck::$paid = [$message->id];

    Outbound::dispatch('2026-11-04 08:00');
    recordMessageSteps();

    expect(array_map(fn (AssistantStep $step) => [$step->kind, $step->result['status'] ?? null, $step->result['status_reason'] ?? null], Outbound::steps($a)))
        ->toBe([[StepKind::Did, 'withdrawn', 'test_paid']]);
});

it('dohledání ukáže, že zpráva odešla: v deníku je „udělal“ jednou', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    TestTransport::$lookup = 'sent';

    Outbound::dispatch('2026-11-03 10:02');
    recordMessageSteps();
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Did)
        ->and($steps[0]->result)->toEqual(['message_id' => $message->id, 'room_id' => $message->room_id, 'initiated_by' => 'assistant', 'status' => 'sent', 'status_reason' => null]);
});

it('táž událost zpracovaná znovu (konzument po pádu) krok ani jeho místo v rozhovoru nezdvojí: klíč kroku je odvozený ze zprávy a pokusu', function () {
    $a = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($a);
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);
    Outbound::dispatch('2026-11-03 10:01');
    $events = array_map(
        fn (object $row) => StoredEvent::fromRow($row, app(EventTypes::class)),
        DB::connection(Connections::OWNER)->table('domain_events')->where('aggregate_id', $message->id)->whereIn('type', ['room.message_queued', 'room.message_status_changed'])->orderBy('seq')->get()->all(),
    );

    foreach ([1, 2] as $ignored) {
        foreach ($events as $event) {
            CompanyContext::run($a->id, fn () => app(RecordMessageSteps::class)->handle($event));
        }
    }

    $steps = Outbound::steps($a);

    expect(array_map(fn ($step) => $step->kind, $steps))->toBe([StepKind::Did])
        ->and($steps[0]->result)->toMatchArray(['status' => 'sent'])
        ->and(messageStepEntries($a, $owner))->toBe([['kind' => 'step_ref', 'step_id' => $steps[0]->id]]);
});

it('zprávu, kterou řemeslník napsal sám (#180), deník parťákovi nepřipíše; odpověď parťáka ano', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $own = app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], 'Píšu sám.', null, 'test:own');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Reply));

    Outbound::dispatch('2026-11-03 10:02');
    recordMessageSteps();

    expect(Outbound::message($a, CompanyActions::string($own->data['message_id'] ?? null, 'Zpráva se nezařadila.'))->status)->toBe(OutboundStatus::Sent)
        ->and(array_map(fn ($step) => $step->result['message_id'] ?? null, Outbound::steps($a)))->toBe([$reply->id]);
});

it('zprávu bez návrhu Bára posílá za vlastníka firmy: krok má jedno místo jen v jeho rozhovoru, ne u člena, i po stažení', function () {
    $a = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($a);
    $member = Companies::user();
    Companies::addMember($a, $member, 'member');
    Outbound::at('2026-11-03 20:00');
    $message = Outbound::initiated($a);
    recordMessageSteps();
    $queued = Outbound::steps($a);
    Rooms::sms($a, '+420731000111', 'Už jsem to vyřešil.');
    Outbound::dispatch('2026-11-04 08:00');
    recordMessageSteps();
    $steps = Outbound::steps($a);

    expect(array_map(fn (AssistantStep $step) => $step->kind, $queued))->toBe([StepKind::Did])
        ->and($queued[0]->result)->toEqual(['message_id' => $message->id, 'room_id' => $message->room_id, 'initiated_by' => 'assistant', 'status' => 'queued'])
        ->and(array_map(fn (AssistantStep $step) => [$step->id, $step->result['status']], $steps))->toBe([[$queued[0]->id, 'withdrawn']])
        ->and(messageStepEntries($a, $owner))->toBe([['kind' => 'step_ref', 'step_id' => $queued[0]->id]])
        ->and(messageStepEntries($a, $member->id))->toBe([]);
});

it('převzetí k odeslání stav kroku zprávy nemění: dokud neodešla, je krok zařazený', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a);
    recordMessageSteps();
    Outbound::at('2026-11-03 10:01');

    expect(CompanyActions::run($a, new ClaimMessage($message->id))->ok())->toBeTrue();
    recordMessageSteps();

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Dispatching)
        ->and(array_map(fn (AssistantStep $step) => [$step->kind, $step->result['status'] ?? null], Outbound::steps($a)))->toBe([[StepKind::Did, 'queued']]);
});
