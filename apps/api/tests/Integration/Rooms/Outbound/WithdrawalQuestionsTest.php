<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Consumers\RecordMessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\AskTradesman;
use App\Domain\Steps\StepKind;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;

/*
 * Stažená zpráva a otázky řemeslníkovi (#36, review #186 kolo 2): otázku zakládá konzument
 * události stažení, takže ji pád dispečera po stažení neztratí, a táž zpráva se dá stáhnout
 * víckrát (po „Poslat i tak?“) bez konfliktu klíče kroku. Konzumenti vidí jen commitnuté
 * události, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    // Člen přidaný po startu konzumentů pošle joby na rod účtu (#992) a pády jména (#1060); synchronní
    // fronta testů by je pustila v konzumentovi a modelu bez připravené odpovědi. Ani jedno tu předmětem není.
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
});
afterEach(fn () => Outbound::resetClock());

function settleWithdrawals(): void
{
    app(EventConsumers::class)->run();
}

it('dispečer spadne hned po stažení: otázku „Poslat i tak?“ založí konzument události stažení', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');

    // Převzetí bez dispečera: stažení se commitne, dispečer už nic dalšího neudělá.
    Outbound::at('2026-11-04 10:05');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));
    $before = Outbound::proposals($a);
    settleWithdrawals();
    settleWithdrawals();
    $proposals = Outbound::proposals($a);

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => 'expired', 'ask' => 'resend'])
        ->and($before)->toBe([])
        ->and($proposals)->toHaveCount(1)
        ->and($proposals[0]->payload['command']['input'])->toMatchArray(['message_id' => $message->id, 'reason' => 'expired']);
});

it('e-mail po 24 h, „Poslat i tak?“, souhlas a pak strop: druhé stažení téže zprávy změní stav téhož kroku bez konfliktu klíče a firmu neodloží', function () {
    // Hodiny testu daleko od skutečného data: den otázky musí být den převzetí, ne den, kdy událost zapsala databáze.
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2030-11-05 10:00');
    $customer = Outbound::customer($a, 'email');
    $old = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::at('2030-11-06 10:00');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2030-11-06 10:05');
    settleWithdrawals();
    $asked = Outbound::proposals($a)[0];

    Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve']);
    settleWithdrawals();
    Outbound::dispatch('2030-11-06 10:06');
    settleWithdrawals();
    $steps = array_values(array_filter(Outbound::steps($a), fn ($step) => ($step->result['message_id'] ?? null) === $old->id));

    $limit = array_values(array_filter(Outbound::proposals($a), fn ($proposal) => ($proposal->payload['kind'] ?? null) === 'initiated_limit'));

    expect(Outbound::message($a, $old->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')->attempt->toBe(2)
        ->and(array_map(fn ($step) => [$step->kind, $step->result['status'], $step->result['status_reason']], $steps))->toBe([[StepKind::Did, 'withdrawn', 'initiated_limit']])
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('company_id', $a->id)
            ->whereIn('idempotency_key', ["outbound:{$old->id}:1:withdrawn:step_status", "outbound:{$old->id}:2:withdrawn:step_status"])->where('outcome', 'ok')->count())->toBe(2)
        ->and($limit)->toHaveCount(1)
        ->and($limit[0])->type->toBe('question')->subject_id->toBe($customer['room'])
        ->and($limit[0]->payload)->toEqual(['kind' => 'initiated_limit', 'local_date' => '2030-11-06', 'limit' => 3, 'withdrawal' => ['message_id' => $old->id, 'attempt' => 2, 'text' => $old->body, 'channel' => $old->channel]])
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('company_id', $a->id)->count())->toBe(0);
});

it('hodiny PHP napřed před databází: zpráva zákazníka po provedení souhlasu „Poslat i tak?“ zprávu zastaví', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    Outbound::dispatch('2026-11-04 10:05');
    settleWithdrawals();
    $asked = Outbound::proposals($a)[0];
    $tradesman = Proposals::tradesman($a);

    // Hodiny PHP jdou dvě minuty napřed před databází (#756 A5): souhlas i zpráva zákazníka jsou na hodinách databáze.
    Outbound::skewed('2026-11-04 10:05:10', '2026-11-04 10:07:10');
    expect(Proposals::answer($a, $tradesman, $asked->id, ['decision' => 'approve'])->ok())->toBeTrue();
    settleWithdrawals();
    Outbound::skewed('2026-11-04 10:05:30', '2026-11-04 10:07:30');
    Outbound::write($a, ['room' => $message->room_id, 'input' => '', 'person' => (string) Outbound::roomPerson($a, $message->room_id)], 'email');
    Outbound::dispatch('2026-11-04 10:06:10');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('customer_wrote')->attempt->toBe(2)
        ->and(TestTransport::$sent)->toHaveCount(0);
});

it('konzumenti čtou stav, pokus a důvod z události: krok i otázka po zaostalém zpracování mají původní stažení', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    Outbound::at('2026-11-04 10:05');
    CompanyActions::run($a, new ClaimMessage($message->id));
    $withdrawal = withdrawalEvents($a, $message->id)[0];
    CompanyContext::run($a->id, fn () => app(AskTradesman::class)->handle($withdrawal));
    $asked = Outbound::proposals($a)[0];
    Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve']);

    // Zpráva je mezi tím zase ve frontě (pokus 2, bez důvodu); konzument kroků zaostal a zpracuje
    // v pořadí logu zařazení a pak stažení.
    expect(CompanyActions::run($a, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    foreach ([queuedEvent($a, $message->id), $withdrawal] as $event) {
        CompanyContext::run($a->id, fn () => app(RecordMessageSteps::class)->handle($event));
    }
    $steps = Outbound::steps($a);

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Queued)->attempt->toBe(2)->status_reason->toBeNull()
        ->and($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Did)
        ->and($steps[0]->result)->toMatchArray(['status' => 'withdrawn', 'status_reason' => 'expired'])
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('company_id', $a->id)
            ->where('idempotency_key', "outbound:{$message->id}:1:withdrawn:step_status")->exists())->toBeTrue();
});

/**
 * Události změny stavu zprávy z logu od nejstarší.
 *
 * @return list<StoredEvent>
 */
function withdrawalEvents(Company $company, string $messageId): array
{
    return array_values(array_map(
        fn (object $row) => StoredEvent::fromRow($row, app(EventTypes::class)),
        DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $company->id)->where('aggregate_id', $messageId)
            ->where('type', 'room.message_status_changed')->orderBy('seq')->get()->all(),
    ));
}

/** Událost zařazení zprávy z logu. */
function queuedEvent(Company $company, string $messageId): StoredEvent
{
    return StoredEvent::fromRow(
        DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $company->id)->where('aggregate_id', $messageId)
            ->where('type', 'room.message_queued')->sole(),
        app(EventTypes::class),
    );
}
