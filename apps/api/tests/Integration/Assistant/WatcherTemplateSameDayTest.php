<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Pojistka „stejná šablona témuž zákazníkovi nejvýš jednou za den“ (`TemplateGuards::SAME_TODAY`) a zprávy, které
 * přeověření stáhlo (review #1349 L1). Pravidlo platí pro všechny šablony, ne jen pro omluvu: zpráva stažená, protože
 * její obsah přestal platit (přeověření, které se při opakování neptá, `Recheck::askOnRetry()`, nebo konec platnosti,
 * #231), se nepočítá. Jiná stažená nebo vrácená zpráva se počítá dál, a stejně zpráva, jejíž dřívější pokus zákazník
 * možná dostal (review #2238 S1). Na připomínce nepotvrzeného termínu (`confirm_reminder`). Šev 3 s fake
 * modelem nad podnětem, skutečná fronta odchozích zpráv s hodinami databáze. Řemeslník v pondělí 9. 11. 2026 nabídl
 * středu 11. 11. v 9:00, připomínka se zařadí v úterý v 6:30 a čeká na okno firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník mezitím změní čas nabídky | stažená (`appointment_not_awaiting`), týž den odejde připomínka nového času |
 * | zákazník mezitím napíše, nebo řemeslník zprávu vrátí | druhá připomínka téhož dne odmítnuta (`SAME_TODAY`) |
 * | řemeslník mezitím řekne „u termínů se ptej“ | stažená (`agreement_asks`), týž den se Bára zeptá kartou (#2537) |
 * | registr bez přeověření, které se neptá | `withoutStale()` nevynechá zprávu staženou přeověřením, jen tu po platnosti |
 * | připomínka zařazená večer čeká na ranní okno, další tah přijde ráno před ním | počítá se, i když nese včerejší den: druhá odmítnuta (`SAME_TODAY`), odejde jedna |
 * | stažená (neplatný obsah i konec platnosti) je až nový pokus zprávy, o které se neví, jestli došla | počítá se: druhá připomínka téhož dne odmítnuta (`SAME_TODAY`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností zákazníka scény, který připomene termín `$appointment`; vrátí model. */
function sameDayReminder(Appointments $scene, string $appointment): FakeModel
{
    WatcherThoughts::cue($scene);

    return WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder'));
}

/**
 * Připomínky v místnosti zákazníka scény.
 *
 * @return list<RoomMessage>
 */
function sameDayReminders(Appointments $scene): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === ReminderTemplate::NAME));
}

/** Nabídka řemeslníka na středu 11. 11. v 9:00 a připomínka k ní, zařazená v úterý v 6:30; vrátí termín a zprávu. */
function sameDayQueued(Appointments $scene): array
{
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 06:30');
    sameDayReminder($scene, $id);
    $queued = sameDayReminders($scene);
    expect($queued)->toHaveCount(1)
        ->and($queued[0]->held_until)->not->toBeNull();

    return [$id, $queued[0]];
}

it('řemeslník změní čas nabídky: stažená připomínka se nepočítá a týž den odejde připomínka nového času', function () {
    $scene = Appointments::scene();
    [$id, $queued] = sameDayQueued($scene);
    Outbound::at('2026-11-10 07:00');
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 14:00')));
    Outbound::dispatch('2026-11-10 09:00');

    sameDayReminder($scene, $id);
    $again = array_values(array_filter(sameDayReminders($scene), fn (RoomMessage $message) => $message->id !== $queued->id));
    Outbound::dispatch('2026-11-10 09:02');

    expect(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_awaiting')
        ->and($again)->toHaveCount(1)
        ->and([$queued->local_date, $again[0]->local_date])->toBe(['2026-11-10', '2026-11-10'])
        ->and(Outbound::message($scene->company, $again[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toContain('čtvrtek 12. 11. ve 14:00');
});

it('řemeslník mezitím řekne „u termínů se ptej“: zpráva neodejde a týž den se ho Bára zeptá kartou', function () {
    $scene = Appointments::scene();
    [$id, $queued] = sameDayQueued($scene);
    Outbound::at('2026-11-10 07:00');
    // Užší než povolení firmy, takže platí pro tohohle zákazníka místo něj.
    Rules::id(Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']));
    Outbound::dispatch('2026-11-10 09:00');
    GrantedAreas::install(granted: false);

    sameDayReminder($scene, $id);

    expect(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_asks')
        ->and(sameDayReminders($scene))->toHaveCount(1)
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($scene->company)))->toBe(['notice', 'approval']);
});

it('zpráva stažená jinak než pro neplatný obsah, nebo vrácená řemeslníkem, se počítá: druhá připomínka téhož dne neodejde', function (Closure $meanwhile, OutboundStatus $status, ?string $reason) {
    $scene = Appointments::scene();
    [$id, $queued] = sameDayQueued($scene);
    Outbound::at('2026-11-10 07:00');
    $meanwhile($scene, $queued);
    Outbound::dispatch('2026-11-10 09:00');

    $model = sameDayReminder($scene, $id);

    expect(Outbound::message($scene->company, $queued->id))->status->toBe($status)->status_reason->toBe($reason)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::SAME_TODAY, ReminderTemplate::NAME))
        ->and(sameDayReminders($scene))->toHaveCount(1);
})->with([
    'zákazník mezitím napsal' => [function (Appointments $scene): void {
        Rooms::sms($scene->company, '777123456', 'Ještě se ozvu.');
    }, OutboundStatus::Withdrawn, 'customer_wrote'],
    'řemeslník zprávu vrátil' => [function (Appointments $scene, RoomMessage $queued): void {
        expect(Outbound::undo($scene->company, $queued->id)->ok())->toBeTrue();
    }, OutboundStatus::Undone, null],
]);

it('stažený nový pokus zprávy, o které se neví, jestli došla, se počítá: zákazník první možná dostal a druhá týž den neodejde', function (string $reason) {
    $scene = Appointments::scene();
    [$id, $queued] = sameDayQueued($scene);
    Outbound::at('2026-11-10 09:00');
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $queued->id)
        ->update(['status' => OutboundStatus::Withdrawn->value, 'status_reason' => $reason, 'retries_unknown' => true]);

    $model = sameDayReminder($scene, $id);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::SAME_TODAY, ReminderTemplate::NAME))
        ->and(sameDayReminders($scene))->toHaveCount(1);
})->with(['konec platnosti' => ['past_valid_until'], 'neplatný obsah' => ['appointment_not_awaiting']]);

it('připomínka zařazená večer ještě čeká ve frontě: ranní tah před oknem druhou nezařadí a zákazník dostane jednu', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $neighbour = $scene->otherCustomer();
    $neighbourId = $neighbour->held($scene->tradesman(), Appointments::slot('2026-11-11 13:00'));
    Outbound::at('2026-11-09 21:30');
    // Připomínka jiného zákazníka čeká taky; jeho fronta se do téhle místnosti nepočítá.
    sameDayReminder($neighbour, $neighbourId);
    sameDayReminder($scene, $id);
    $evening = sameDayReminders($scene);

    Outbound::at('2026-11-10 06:30');
    $model = sameDayReminder($scene, $id);
    Outbound::dispatch('2026-11-10 09:00');
    $reminders = sameDayReminders($scene);

    expect(sameDayReminders($neighbour))->toHaveCount(1)
        ->and($evening)->toHaveCount(1)
        ->and([$evening[0]->status, $evening[0]->local_date])->toBe([OutboundStatus::Queued, '2026-11-09'])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::QUEUED, ReminderTemplate::NAME))
        ->and($reminders)->toHaveCount(1)
        ->and([$reminders[0]->status, $reminders[0]->local_date])->toBe([OutboundStatus::Sent, '2026-11-10']);
});

it('registr bez přeověření, které se při opakování neptá, zprávu staženou přeověřením nevynechá', function () {
    $scene = Appointments::scene();
    [$id, $queued] = sameDayQueued($scene);
    Outbound::at('2026-11-10 07:00');
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 14:00')));
    Outbound::dispatch('2026-11-10 09:00');
    $counted = fn (Rechecks $rechecks): int => CompanyContext::run($scene->company->id, fn () => $rechecks->withoutStale(RoomMessage::query()->whereKey($queued->id))->count());

    expect(Outbound::message($scene->company, $queued->id)->status_reason)->toBe('appointment_not_awaiting')
        ->and($counted(new Rechecks([new PaidRecheck])))->toBe(1)
        ->and($counted(app(Rechecks::class)))->toBe(0);
});
