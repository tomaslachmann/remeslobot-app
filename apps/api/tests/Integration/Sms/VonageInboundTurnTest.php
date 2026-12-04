<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Quarantine\Extraction;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Sms\VonageWebhooks;

/*
 * Příchozí SMS z Vonage na společné cestě s výlohou (#241): webhook zprávu uloží jako čekající na karanténu
 * a odpoví bez modelu, karanténa běží v jobu (#1758), po ní proběhne tah v režimu `customer` a odpověď odejde
 * kanálem SMS přes falešný ovladač. Evidence doručení je mimo RLS a bez osobních údajů.
 * S čistou databází: tah i evidence se čtou po skutečném commitu (evidenci čte jen vlastník schématu).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->secret = VonageWebhooks::configureSecret();
    $this->company = Companies::create('Hájek instalatérství');
    config(['vonage.assistant_number' => ['number' => '+420228880000', 'company_id' => $this->company->id]]);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('po příchozí SMS proběhne karanténa v jobu, pak tah v režimu customer a odpověď odejde kanálem SMS', function () {
    Outbound::at('2026-11-03 10:00');
    // Konzumenti logu začínají od teď: založit je před zprávou, ať ji uvidí.
    Turns::drainEvents();
    $body = VonageWebhooks::inboundSms('420777123456', '420228880000', 'Kape mi baterie, kdy byste mohl přijít?', (string) Str::uuid());
    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    $room = CompanyContext::run($this->company->id, fn () => DB::table('rooms')->sole()->id);
    FakeModel::swap([ReplyTurns::call('Kde se oprava bude dělat?'), ReplyTurns::checkPasses()]);

    // Tah na zprávu před karanténou nezačne: z příjmu jde jen job karantény.
    Turns::drainEvents();
    Queue::assertPushed(ScreenInboundMessage::class, 1);
    Queue::assertNotPushed(RunAssistantTurn::class);
    app()->call([Queue::pushed(ScreenInboundMessage::class)->first(), 'handle']);

    Turns::drainEvents();
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $room && $job->mode === AssistantMode::Customer);
    app()->call([Queue::pushed(RunAssistantTurn::class)->first(), 'handle']);
    Outbound::dispatch('2026-11-03 10:02');

    expect(Turns::all($this->company)[0]->mode)->toBe('customer')
        ->and(Turns::outbound($this->company, $room))->toHaveCount(1)
        ->and(Turns::outbound($this->company, $room)[0]['channel'])->toBe('sms')
        ->and(Outbound::sms())->toHaveCount(1)
        ->and(Outbound::sms()[0]['phone'])->toBe('+420777123456')
        ->and(Outbound::sms()[0]['text'])->toEndWith('Kde se oprava bude dělat?');
});

it('webhook odpoví bez volání modelu a opakovaný webhook téže zprávy karanténu znovu nespustí (#1758)', function () {
    // Karanténa, která by při volání v požadavku webhooku shodila odpověď.
    app()->bind(Quarantine::class, fn () => new class implements Quarantine
    {
        public function extract(string $text, string $source): Extraction
        {
            throw new LogicException('Karanténa se v požadavku webhooku volat nesmí.');
        }
    });
    $fake = FakeModel::swap([]);
    Turns::drainEvents();
    $body = VonageWebhooks::inboundSms('420777123456', '420228880000', 'Kape mi baterie.', (string) Str::uuid());

    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    Turns::drainEvents();

    $message = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->sole());
    expect($fake->prompts())->toBe([])
        ->and($message->quarantine)->toBe(Extraction::PENDING);
    Queue::assertPushed(ScreenInboundMessage::class, 1);
});

it('evidence doručení má jen poskytovatele, ID zprávy a firmu, žádné osobní údaje', function () {
    $uuid = (string) Str::uuid();
    $body = VonageWebhooks::inboundSms('420777123456', '420228880000', 'Jsem Jan Novák, kape mi baterie.', $uuid);
    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    $owner = DB::connection(Connections::OWNER);
    $columns = array_column($owner->select("select column_name from information_schema.columns where table_schema = 'public' and table_name = 'inbound_deliveries' order by ordinal_position"), 'column_name');
    $forbidden = ['from', 'to', 'text', 'body', 'phone', 'number', 'sender', 'sender_address', 'recipient', 'conversation_key', 'payload', 'email', 'name'];
    $rows = $owner->table('inbound_deliveries')->get()->map(fn (object $row) => (array) $row)->all();

    expect($columns)->toBe(['provider', 'provider_message_id', 'company_id', 'created_at'])
        ->and(array_intersect($columns, $forbidden))->toBe([])
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['provider' => 'vonage', 'provider_message_id' => $uuid, 'company_id' => $this->company->id])
        ->and($rows)->toContainNoPersonalData(['+420777123456', '+420228880000', 'Jan Novák', 'Jsem Jan Novák, kape mi baterie.']);
});

it('evidenci doručení po retenci smaže hodinový úklid pod retenční rolí, novější řádek zůstane', function () {
    $old = (string) Str::uuid();
    $fresh = (string) Str::uuid();
    foreach ([$old, $fresh] as $uuid) {
        VonageWebhooks::post($this, VonageWebhooks::inboundSms('420777123456', '420228880000', 'Kape mi baterie.', $uuid), $this->secret)->assertNoContent();
    }
    $owner = DB::connection(Connections::OWNER);
    $owner->update("update inbound_deliveries set created_at = now() - make_interval(hours => ?) - interval '1 minute' where provider_message_id = ?", [config('vonage.inbound_delivery_retention_hours'), $old]);

    $this->artisan('model:prune', ['--model' => [InboundDelivery::class]])->assertSuccessful();

    expect($owner->table('inbound_deliveries')->pluck('provider_message_id')->all())->toBe([$fresh]);
});

it('úklid evidence doručení běží každou hodinu', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'InboundDelivery'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('35 * * * *');
});
