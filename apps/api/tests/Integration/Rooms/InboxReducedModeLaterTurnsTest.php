<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Events\EventConsumers;
use App\Domain\Quarantine\Extraction;
use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Quarantine\QuarantineReplies;
use Tests\Support\Rooms;
use Tests\Support\Subscriptions;

/*
 * Kdo zprávu z úsporného režimu (#1136, karanténa ji nečetla, `status: skipped`) později čte s modelem. Tah po návratu
 * z úsporného režimu ji před prvním voláním modelu dočte karanténou (#1758 část B, rozhodnutí orchestrátora 4. 12. 2026),
 * nejvýš jednou; zprávu, u které karanténa selhala, znovu nečte. Navazující tah po odpovědi řemeslníka, který pojistka
 * pouští s modelem i v úsporném režimu (#1121), ji dostane jako nepřečtenou (`status: failed`), tedy s textem a varováním
 * jako při výpadku karantény (zakladatel 15. 11. 2026, #105; orchestrátor 17. 11. 2026, review #1144 S1). Šev 1 a 3, fake model.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Skutečná karanténa s fake modelem místo pevné z `TestCase`.
    app()->bind(Quarantine::class, ModelQuarantine::class);
});

afterEach(fn () => Turns::repairInserts());

const LATER_TURNS_PHONE = '+420777123456';

const LATER_TURNS_BODY = 'Kape mi baterie, šlo by to ve čtvrtek?';

/** Volání karantény v promptech fake modelu. */
function laterTurnsQuarantineCalls(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ModelQuarantine::PURPOSE));
}

it('po návratu z úsporného režimu tah zprávu z úsporného režimu před voláním modelu přečte karanténou', function () {
    Turns::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    $quiet = FakeModel::swap([]);
    $sms = Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY);
    $stored = Rooms::message($a, (string) $sms->messageId)->quarantine;
    CompanyActions::run($a, SwitchReducedMode::leave(TrialEndReason::NAME));
    $model = FakeModel::swap([QuarantineReplies::read(['injection_suspected' => true]), Reply::withText('Ozvu se.'), ReplyTurns::forcedFails()]);

    Turns::run($a, (string) $sms->roomId);

    // Zachycená zpráva jde do tahu s výsledkem karantény (příznak podezření), ne syrová jako nepřečtená.
    expect($quiet->prompts())->toBe([])
        ->and($stored)->toBe(Extraction::SKIPPED)
        ->and($model->prompts()[0]->purpose)->toBe(ModelQuarantine::PURPOSE)
        ->and(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0])->toMatchArray(['body' => LATER_TURNS_BODY])
        ->and(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0]['quarantine'])->toMatchArray(['status' => 'read', 'injection_suspected' => true])
        ->and(Rooms::message($a, (string) $sms->messageId)->quarantine)->toMatchArray(['status' => 'read', 'injection_suspected' => true]);
});

it('zprávu z úsporného režimu karanténa dočte nejvýš jednou a další tah tím nespustí', function () {
    Queue::fake();
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    FakeModel::swap([]);
    $sms = Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY);
    CompanyActions::run($a, SwitchReducedMode::leave(TrialEndReason::NAME));
    app(EventConsumers::class)->run();
    $screened = count(People::events($a, 'room.message_screened'));
    $turnJobs = Queue::pushed(RunAssistantTurn::class)->count();
    $first = FakeModel::swap([QuarantineReplies::read()]);
    app(Inbox::class)->screen($a->id, (string) $sms->messageId);
    $read = Rooms::message($a, (string) $sms->messageId)->quarantine;
    $again = FakeModel::swap([]);

    app(Inbox::class)->screen($a->id, (string) $sms->messageId);
    app(EventConsumers::class)->run();

    expect(laterTurnsQuarantineCalls($first))->toBe(1)
        ->and($again->prompts())->toBe([])
        ->and(Rooms::message($a, (string) $sms->messageId)->quarantine)->toBe($read)
        ->and($read['status'])->toBe('read')
        // Dodatečné čtení nezapíše `room.message_screened`, takže nevznikne další tah.
        ->and(People::events($a, 'room.message_screened'))->toHaveCount($screened)
        ->and(Queue::pushed(RunAssistantTurn::class))->toHaveCount($turnJobs);
});

it('v jednom tahu karanténa dočte nejvýš pět nejnovějších zpráv z úsporného režimu, starší dostane jako nepřečtené', function () {
    Turns::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    FakeModel::swap([]);
    $messages = array_map(fn (int $i) => Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY.' ('.$i.')'), range(1, 7));
    CompanyActions::run($a, SwitchReducedMode::leave(TrialEndReason::NAME));
    $model = FakeModel::swap([...array_fill(0, 5, QuarantineReplies::read()), Reply::withText('Ozvu se.'), ReplyTurns::forcedFails()]);

    Turns::run($a, (string) $messages[0]->roomId);

    $statuses = array_map(fn ($sms) => Rooms::message($a, (string) $sms->messageId)->quarantine['status'], $messages);
    $inputs = array_column(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true), 'quarantine');
    expect(laterTurnsQuarantineCalls($model))->toBe(5)
        ->and($statuses)->toBe(['skipped', 'skipped', 'read', 'read', 'read', 'read', 'read'])
        ->and(array_column($inputs, 'status'))->toBe(['failed', 'failed', 'read', 'read', 'read', 'read', 'read']);
});

it('zprávu, u které karanténa selhala, Inbox::screen mimo úsporný režim znovu nečte', function () {
    $a = Companies::create('Hájek instalatérství');
    FakeModel::swap([Reply::withText('tohle není JSON karantény')]);
    $sms = Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY);
    $again = FakeModel::swap([]);

    app(Inbox::class)->screen($a->id, (string) $sms->messageId);

    expect($again->prompts())->toBe([])
        ->and(Rooms::message($a, (string) $sms->messageId)->quarantine)->toBe(['status' => 'failed']);
});

it('v úsporném režimu karanténa zprávu dodatečně nečte a nechá ji na později', function () {
    $a = Companies::create('Hájek instalatérství');
    CompanyActions::run($a, SwitchReducedMode::enter(HardCapReason::NAME));
    $quiet = FakeModel::swap([]);
    $sms = Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY);

    app(Inbox::class)->screen($a->id, (string) $sms->messageId);

    expect($quiet->prompts())->toBe([])
        ->and(Rooms::message($a, (string) $sms->messageId)->quarantine)->toBe(Extraction::SKIPPED)
        ->and(Rooms::message($a, (string) $sms->messageId)->extraction()?->toArray())->toBe(['status' => 'failed']);
});

it('zprávu, u které karanténa selhala, tah dodatečně nečte a dostane ji jako nepřečtenou', function () {
    Turns::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    FakeModel::swap([Reply::withText('tohle není JSON karantény')]);
    $sms = Rooms::sms($a, LATER_TURNS_PHONE, LATER_TURNS_BODY);
    $model = FakeModel::swap([Reply::withText('Ozvu se.'), ReplyTurns::forcedFails()]);

    Turns::run($a, (string) $sms->roomId);

    expect(laterTurnsQuarantineCalls($model))->toBe(0)
        ->and(Rooms::message($a, (string) $sms->messageId)->quarantine)->toBe(['status' => 'failed'])
        ->and(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0]['quarantine'])->toBe(['status' => 'failed']);
});

// Skutečný režim řemeslníka (bez testovacích modulů tahu), jako v `CustomerFollowUpTest`: zavře předání nástrojem.
it('v úsporném režimu navazující tah po odpovědi řemeslníka zavolá model a zprávu zákazníka dostane jako nepřečtenou', function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    // Zákazník scény píše ještě mimo úsporný režim: karanténa ho přečte modelem.
    FakeModel::swap([QuarantineReplies::read()]);
    $scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $company = $scene->company;
    CompanyActions::run($company, SwitchReducedMode::enter(HardCapReason::NAME));
    $quiet = FakeModel::swap([]);
    $room = FollowUpTurns::room($company);
    $quarantineCalls = count($quiet->prompts());
    FollowUpTurns::close($scene, FollowUpTurns::handoff($company, $room), FollowUpTurns::PLAIN);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    $history = Turns::roomHistoryOf(FollowUpTurns::turnPrompt($model));
    $asked = array_values(array_filter($history, fn (array $entry) => $entry['body'] === FollowUpTurns::ASKED));
    expect($quarantineCalls)->toBe(0)
        ->and(Turns::handoffs($company)[0]['payload']['reason'])->toBe('reduced_mode')
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]['quarantine'])->toBe(['status' => 'failed'])
        ->and(laterTurnsQuarantineCalls($model))->toBe(0);
});
