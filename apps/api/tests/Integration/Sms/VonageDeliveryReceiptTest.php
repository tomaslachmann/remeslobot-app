<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as ProposalService;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsResult;
use App\Domain\Sms\SmsSender;
use App\Domain\Sms\Usage\SmsUsage;
use App\Support\Tenancy\Connections;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Sms\VonageWebhooks;

/*
 * Doručenky SMS z Vonage (#1034): nahraná těla webhooku stavu Messages API, podpis vlastním vygenerovaným
 * tajemstvím. Zpráva místnosti odchází falešným ovladačem SMS (nebo dvojníkem portu, který „neví“), takže
 * se skutečný Vonage nevolá. Spárovaná doručenka zapíše i měření SMS (#1035) vlastním spojením mimo transakci
 * testu, proto Integration s čistou databází.
 */

uses(CleanDatabase::class);

const RECEIPT_ASSISTANT_NUMBER = '420228880000';

beforeEach(function () {
    Outbound::registerTestModules();
    $this->secret = VonageWebhooks::configureSecret();
    $this->company = Companies::create('Hájek podlahy');
    config(['vonage.assistant_number' => ['number' => '+'.RECEIPT_ASSISTANT_NUMBER, 'company_id' => $this->company->id]]);
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message->message.' '.json_encode($message->context, JSON_UNESCAPED_UNICODE);
    });
});
afterEach(fn () => Outbound::resetClock());

/**
 * Port SMS, který vrátí `$result` (test ho smí změnit), a před tím zavolá `$during` (souběh doručenky s odesláním).
 *
 * @return object{result: SmsResult}
 */
function receiptSender(SmsResult $result, ?Closure $during = null): object
{
    $sender = new class($result, $during) implements SmsSender
    {
        public function __construct(public SmsResult $result, private ?Closure $during) {}

        public function send(SmsMessage $message): SmsResult
        {
            if ($this->during !== null) {
                ($this->during)($message);
            }

            return $this->result;
        }

        public function delivers(): bool
        {
            return true;
        }
    };
    app()->instance(SmsSender::class, $sender);

    return $sender;
}

/** Zpráva `unknown` po timeoutu, ke které po třech dohledáních vznikla karta „Poslat znovu?“. */
function receiptAsked(Company $company): RoomMessage
{
    receiptSender(SmsResult::unknown());
    $message = receiptDispatched($company);
    foreach (range(1, Dispatcher::LOOKUPS) as $minute) {
        Outbound::dispatch(sprintf('2026-12-04 10:%02d', $minute + 1));
    }
    expect(Outbound::proposals($company))->toHaveCount(1)
        ->and(Outbound::proposals($company)[0]->status)->toBe(ProposalStatus::Pending);

    return $message;
}

/** Odpověď parťáka zákazníkovi `$customer` SMS, odeslaná během plánovače v `$local`. */
function receiptAnswered(Company $company, array $customer, string $local): RoomMessage
{
    $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch($local);

    return Outbound::message($company, $message->id);
}

/** Zpráva parťáka zákazníkovi SMS, odeslaná jedním během plánovače. */
function receiptDispatched(Company $company): RoomMessage
{
    Outbound::at('2026-12-04 10:00');
    $message = Outbound::initiated($company, 'sms');
    Outbound::dispatch('2026-12-04 10:01');

    return Outbound::message($company, $message->id);
}

function receiptPost(mixed $test, string $status, ?string $clientRef, ?string $uuid = null, string $from = RECEIPT_ASSISTANT_NUMBER): TestResponse
{
    return VonageWebhooks::post($test, VonageWebhooks::status($status, $from, $clientRef, $uuid ?? (string) Str::uuid()), $test->secret, VonageWebhooks::STATUS_URI);
}

/** @return array<string, int> Všechno, co doručenka může zapsat. */
function receiptWrites(Company $company): array
{
    return collect(['domain_events', 'action_invocations', 'assistant_steps'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

it('Vonage potvrdí doručení: zpráva má stav doručeno a webhook dostane 204', function () {
    $message = receiptDispatched($this->company);

    $response = receiptPost($this, 'delivered', "{$message->id}:1", $message->provider_message_id);

    $response->assertNoContent();
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/status');
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Delivered)
        ->and(collect(CompanyActions::events($this->company, 'room.message_status_changed'))->last()['payload']['status'] ?? null)->toBe('delivered');
});

it('rejected a undeliverable dají stav selhalo s kódem důvodu; číselný kód Vonage je jen v logu', function (string $status, string $reason) {
    $message = receiptDispatched($this->company);

    receiptPost($this, $status, "{$message->id}:1", $message->provider_message_id)->assertNoContent();

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe($reason)
        ->and(implode("\n", $this->logged))->toContain('1320')->not->toContain('420731000111');
})->with([
    'rejected' => ['rejected', 'provider_rejected'],
    'undeliverable' => ['undeliverable', 'provider_undeliverable'],
]);

it('zpráva unknown po timeoutu se doručenkou s client_ref dostane do sent a delivered a řemeslník nedostane „Poslat znovu?“', function () {
    receiptSender(SmsResult::unknown());
    $message = receiptDispatched($this->company);
    $uuid = (string) Str::uuid();

    receiptPost($this, 'delivered', "{$message->id}:1", $uuid)->assertNoContent();
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-12-04 10:%02d', $minute + 1));
    }

    $statuses = array_map(fn (array $event) => $event['payload']['status'] ?? null, CompanyActions::events($this->company, 'room.message_status_changed'));
    expect($message->status)->toBe(OutboundStatus::Unknown)
        ->and(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Delivered)
        ->provider->toBe('vonage')->provider_message_id->toBe($uuid)
        ->and(array_slice($statuses, -2))->toBe(['sent', 'delivered'])
        ->and(Outbound::proposals($this->company))->toBe([]);
});

it('opakovaná doručenka nic nezmění a nezaloží druhý krok v deníku', function () {
    $message = receiptDispatched($this->company);
    $body = VonageWebhooks::status('delivered', RECEIPT_ASSISTANT_NUMBER, "{$message->id}:1", (string) $message->provider_message_id);
    VonageWebhooks::post($this, $body, $this->secret, VonageWebhooks::STATUS_URI)->assertNoContent();
    $writes = receiptWrites($this->company);

    VonageWebhooks::post($this, $body, $this->secret, VonageWebhooks::STATUS_URI)->assertNoContent();

    expect(receiptWrites($this->company))->toBe($writes)
        ->and(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Delivered);
});

it('opožděná doručenka starší stav nezapíše: submitted ani rejected po delivered nic nezmění', function () {
    $message = receiptDispatched($this->company);
    receiptPost($this, 'delivered', "{$message->id}:1", $message->provider_message_id)->assertNoContent();
    $writes = receiptWrites($this->company);

    receiptPost($this, 'submitted', "{$message->id}:1", $message->provider_message_id)->assertNoContent();
    receiptPost($this, 'rejected', "{$message->id}:1", $message->provider_message_id)->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Delivered)
        ->and(receiptWrites($this->company)['domain_events'])->toBe($writes['domain_events']);
});

it('doručenka s neplatným podpisem vrátí 401 a nic nezmění', function () {
    $message = receiptDispatched($this->company);
    $body = VonageWebhooks::status('delivered', RECEIPT_ASSISTANT_NUMBER, "{$message->id}:1", (string) $message->provider_message_id);

    $response = VonageWebhooks::post($this, $body, bin2hex(random_bytes(32)), VonageWebhooks::STATUS_URI);

    $response->assertUnauthorized();
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/status');
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('doručenka z čísla, které není číslem parťáka, nic nezmění a dostane 2xx', function () {
    $message = receiptDispatched($this->company);
    $writes = receiptWrites($this->company);

    receiptPost($this, 'delivered', "{$message->id}:1", $message->provider_message_id, from: '420228889999')->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(receiptWrites($this->company))->toBe($writes);
});

it('doručenka, která předběhne výsledek odeslání, vrátí 503 a Vonage ji zopakuje; pak se zapíše', function () {
    $uuid = (string) Str::uuid();
    $test = $this;
    $race = null;
    receiptSender(SmsResult::accepted('vonage', $uuid), function (SmsMessage $sms) use ($test, $uuid, &$race) {
        $race = receiptPost($test, 'delivered', $sms->reference, $uuid);
    });
    $message = receiptDispatched($this->company);

    $race?->assertStatus(503);
    ApiContract::matches($race, 'POST', '/webhooks/vonage/messages/status');
    expect($message->status)->toBe(OutboundStatus::Sent);

    receiptPost($this, 'delivered', "{$message->id}:1", $uuid)->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Delivered);
});

it('doručenka k neznámé referenci, pokusu, který zpráva nemá, nebo SMS bez reference vrátí 2xx, nic nezmění a log je bez čísel', function (Closure $reference) {
    $message = receiptDispatched($this->company);
    $writes = receiptWrites($this->company);

    receiptPost($this, 'delivered', $reference($message), $message->provider_message_id)->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(receiptWrites($this->company)['domain_events'])->toBe($writes['domain_events'])
        ->and(implode("\n", $this->logged))->not->toContain('420731000111')->not->toContain(RECEIPT_ASSISTANT_NUMBER);
})->with([
    'cizí zpráva' => [fn (RoomMessage $m) => Str::uuid().':1'],
    'poškozená reference' => [fn (RoomMessage $m) => 'room-message:1'],
    'pokus, který ještě nebyl' => [fn (RoomMessage $m) => "{$m->id}:2"],
    'bez reference (kód k přihlášení)' => [fn (RoomMessage $m) => null],
]);

it('opožděná doručenka staršího pokusu nic nezmění: zpráva po „Poslat znovu“ na pokusu 2, doručenka nese :1', function () {
    $message = receiptAsked($this->company);
    $sender = receiptSender(SmsResult::unknown());
    $asked = Outbound::proposals($this->company)[0];
    Proposals::answer($this->company, Proposals::tradesman($this->company), $asked->id, ['decision' => 'approve']);
    expect(CompanyActions::run($this->company, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    $sender->result = SmsResult::accepted('vonage', (string) Str::uuid());
    Outbound::dispatch('2026-12-04 10:30');
    $resent = Outbound::message($this->company, $message->id);
    $writes = receiptWrites($this->company);

    receiptPost($this, 'rejected', "{$message->id}:1")->assertNoContent();

    expect($resent)->attempt->toBe(2)->status->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Sent)->status_reason->toBeNull()
        ->and(receiptWrites($this->company)['domain_events'])->toBe($writes['domain_events']);
});

it('rejected a pak undeliverable k témuž pokusu: 204, stav a důvod z první doručenky zůstanou', function () {
    $message = receiptDispatched($this->company);

    receiptPost($this, 'rejected', "{$message->id}:1", $message->provider_message_id)->assertNoContent();
    receiptPost($this, 'undeliverable', "{$message->id}:1", $message->provider_message_id)->assertNoContent();

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('provider_rejected');
});

it('delivered po failed nic nezmění', function () {
    $message = receiptDispatched($this->company);
    receiptPost($this, 'rejected', "{$message->id}:1", $message->provider_message_id)->assertNoContent();
    $writes = receiptWrites($this->company);

    receiptPost($this, 'delivered', "{$message->id}:1", $message->provider_message_id)->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Failed)
        ->and(receiptWrites($this->company)['domain_events'])->toBe($writes['domain_events']);
});

it('zpráva unknown po timeoutu s doručenkou rejected je selhalo s kódem důvodu', function () {
    receiptSender(SmsResult::unknown());
    $message = receiptDispatched($this->company);

    receiptPost($this, 'rejected', "{$message->id}:1")->assertNoContent();

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('provider_rejected');
});

it('doručenka z čísla firmy B s referencí zprávy firmy A vrátí 204 a nic nezmění', function () {
    $message = receiptDispatched($this->company);
    $other = Companies::create('Novák elektro');
    config(['vonage.assistant_number' => ['number' => '+'.RECEIPT_ASSISTANT_NUMBER, 'company_id' => $other->id]]);
    $writes = [receiptWrites($this->company), receiptWrites($other)];

    receiptPost($this, 'delivered', "{$message->id}:1", $message->provider_message_id)->assertNoContent();

    $usages = fn (string $companyId) => SmsUsage::on(Connections::OWNER)->where('company_id', $companyId)->get();
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and($usages($other->id))->toHaveCount(0)
        // Firma A má jen řádek z odeslání (části spočítané z textu); cizí doručenka k němu nic nepřidala.
        ->and($usages($this->company->id)->map(fn (SmsUsage $u) => [$u->parts_source, $u->price_micro])->all())->toBe([['computed', null]])
        ->and([receiptWrites($this->company)['domain_events'], receiptWrites($other)['domain_events']])->toBe([$writes[0]['domain_events'], $writes[1]['domain_events']]);
});

it('doručenka k zprávě s kartou „Poslat znovu?“ kartu stáhne', function (string $status, OutboundStatus $expected) {
    $message = receiptAsked($this->company);

    receiptPost($this, $status, "{$message->id}:1")->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe($expected)
        ->and(Outbound::proposals($this->company))->toHaveCount(1)
        ->and(Outbound::proposals($this->company)[0]->status)->toBe(ProposalStatus::Withdrawn);
})->with([
    'delivered' => ['delivered', OutboundStatus::Delivered],
    'rejected' => ['rejected', OutboundStatus::Failed],
]);

it('po doručence rejected k odeslané zprávě nenese další zpráva parťáka oznámení AI znovu („Jen po odeslání“)', function () {
    Outbound::at('2026-12-04 10:00');
    $customer = Outbound::customer($this->company, 'sms');
    $first = receiptAnswered($this->company, $customer, '2026-12-04 10:02');

    receiptPost($this, 'rejected', "{$first->id}:1", $first->provider_message_id)->assertNoContent();
    $second = receiptAnswered($this->company, $customer, '2026-12-04 10:04');

    expect($first)->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeTrue()
        ->and(Outbound::message($this->company, $first->id)->status)->toBe(OutboundStatus::Failed)
        ->and($second)->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse();
});

it('zpráva, která selhala už při odeslání (bez ID poskytovatele), oznámení AI dál dluží', function () {
    $sender = receiptSender(SmsResult::rejected('provider_invalid_message'));
    Outbound::at('2026-12-04 10:00');
    $customer = Outbound::customer($this->company, 'sms');
    $first = receiptAnswered($this->company, $customer, '2026-12-04 10:02');

    $sender->result = SmsResult::accepted('vonage', (string) Str::uuid());
    $second = receiptAnswered($this->company, $customer, '2026-12-04 10:04');

    expect($first)->status->toBe(OutboundStatus::Failed)->provider_message_id->toBeNull()
        ->and($second)->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeTrue();
});

it('spárovaná doručenka uloží k pokusu cenu, měnu a počet částí od Vonage; nespárovaná měření nezapíše', function () {
    $message = receiptDispatched($this->company);
    $usage = ['usage' => ['currency' => 'EUR', 'price' => '0.1178'], 'sms' => ['count_total' => '2']];
    $post = fn (string $clientRef) => VonageWebhooks::post($this, VonageWebhooks::status('delivered', RECEIPT_ASSISTANT_NUMBER, $clientRef, (string) Str::uuid(), $usage), $this->secret, VonageWebhooks::STATUS_URI)->assertNoContent();
    $usages = fn () => SmsUsage::on(Connections::OWNER)->where('company_id', $this->company->id)->get()->keyBy('reference')->all();

    $post(Str::uuid().':1');
    $post("{$message->id}:2");
    $unmatched = $usages();
    $post("{$message->id}:1");

    expect(array_keys($unmatched))->toBe(["{$message->id}:1"])
        ->and($unmatched["{$message->id}:1"])->price_micro->toBeNull()->parts_source->toBe('computed')
        ->and($usages()["{$message->id}:1"])->parts->toBe(2)->parts_source->toBe('provider')->price_micro->toBe(117800)->currency->toBe('EUR');
});

it('stav zapsaný, stažení karty minule spadlo: opakovaná doručenka kartu stáhne', function () {
    $message = receiptAsked($this->company);
    $uuid = (string) Str::uuid();
    // Jako by první doručenka zapsala stav a webhook spadl dřív, než kartu stáhl: týž klíč, jaký skládá doručenka.
    CompanyActions::run($this->company, new RecordDispatch($message->id, 1, OutboundStatus::Sent, 'vonage', $uuid), "outbound:{$message->id}:1:receipt:sent");
    expect(Outbound::proposals($this->company)[0]->status)->toBe(ProposalStatus::Pending);

    receiptPost($this, 'submitted', "{$message->id}:1", $uuid)->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($this->company)[0]->status)->toBe(ProposalStatus::Withdrawn);
});

it('doručenka stáhne jen kartu svého pokusu, otevřenou kartu jiného pokusu nechá', function () {
    $message = receiptAsked($this->company);
    $asked = Outbound::proposals($this->company)[0];
    Proposals::answer($this->company, Proposals::tradesman($this->company), $asked->id, ['decision' => 'approve']);
    expect(CompanyActions::run($this->company, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    // Pokus 2 taky „neví“: k zprávě jde založit další kartu, tady se starým pokusem v klíči.
    Outbound::dispatch('2026-12-04 10:30');
    expect(Outbound::message($this->company, $message->id))->attempt->toBe(2)->status->toBe(OutboundStatus::Unknown);
    $other = app(ProposalService::class)->raise(Actor::assistant($this->company->id), new RaiseProposal(
        ApprovalType::NAME,
        RoomSubject::NAME,
        $message->room_id,
        ['command' => ['type' => ResendMessageCommand::NAME, 'input' => ['message_id' => $message->id, 'person_id' => Outbound::roomPerson($this->company, $message->room_id)]]],
        "outbound:{$message->id}:1:unknown-again",
        about: About::card(),
    ));
    expect($other->ok())->toBeTrue((string) $other->reason);

    receiptPost($this, 'delivered', "{$message->id}:2")->assertNoContent();

    $open = array_values(array_filter(Outbound::proposals($this->company), fn ($card) => $card->status === ProposalStatus::Pending));
    expect(Outbound::message($this->company, $message->id))->attempt->toBe(2)->status->toBe(OutboundStatus::Delivered)
        ->and($open)->toHaveCount(1)
        ->and($open[0]->idempotency_key)->toBe("outbound:{$message->id}:1:unknown-again");
});
