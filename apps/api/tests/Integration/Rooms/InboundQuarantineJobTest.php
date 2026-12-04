<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Quarantine\Extraction;
use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Quarantine\QuarantineReplies;
use Tests\Support\Rooms;

/*
 * Karanténa příchozí zprávy v jobu před tahem (#1758, šev 1 a 3): příjem zprávu uloží jako čekající a model
 * nevolá, job ji přečte a teprve pak na ni začne tah. Zprávy se tu přijímají přímo přes `Inbox`, ne přes harness
 * `Rooms`, který karanténu doběhne hned.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(Quarantine::class, ModelQuarantine::class);
});

const SCREEN_PHONE = '+420777123456';

/** SMS přijatá jako od webhooku: čeká na karanténu. */
function pendingSms(Company $company, string $body): ReceivedMessage
{
    return app(Inbox::class)->receive($company->id, new IncomingMessage('sms', 'vonage', (string) Str::uuid7(), $body, senderAddress: SCREEN_PHONE));
}

function screenJob(Company $company, ReceivedMessage $received): ScreenInboundMessage
{
    return new ScreenInboundMessage($company->id, (string) $received->messageId);
}

/** @return list<Prompt> */
function screenPrompts(FakeModel $fake, string $purpose): array
{
    return array_values(array_filter($fake->prompts(), fn (Prompt $prompt) => $prompt->purpose === $purpose));
}

it('tah nevezme zprávu, která čeká na karanténu, ani zprávy za ní; po karanténě vezme obě v pořadí', function () {
    $a = Companies::create('Hájek instalatérství');
    $fake = FakeModel::swap([QuarantineReplies::read(), QuarantineReplies::read(), Reply::withText('Ozvu se.'), ReplyTurns::forcedFails()]);
    $first = pendingSms($a, 'Kape mi baterie.');
    Rooms::sms($a, SCREEN_PHONE, 'A ještě ten kohoutek.');

    $waiting = Turns::run($a, (string) $first->roomId);
    $turnsBefore = Turns::all($a);
    app()->call([screenJob($a, $first), 'handle']);
    Turns::run($a, (string) $first->roomId);

    $inputs = json_decode(Turns::inputsOf(screenPrompts($fake, Prompt::PURPOSE_TURN)[0]), true);
    expect($waiting)->toBeFalse()
        ->and($turnsBefore)->toBe([])
        ->and(array_column($inputs, 'body'))->toBe(['Kape mi baterie.', 'A ještě ten kohoutek.'])
        ->and(array_column(array_column($inputs, 'quarantine'), 'status'))->toBe(['read', 'read']);
});

it('příjem model nevolá a opakovaný job zprávu, která už nečeká, nečte znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $fake = FakeModel::swap([QuarantineReplies::read()]);
    $received = pendingSms($a, 'Kape mi baterie.');
    $pending = Rooms::message($a, (string) $received->messageId)->quarantine;

    app()->call([screenJob($a, $received), 'handle']);
    app()->call([screenJob($a, $received), 'handle']);

    expect($pending)->toBe(Extraction::PENDING)
        ->and(screenPrompts($fake, ModelQuarantine::PURPOSE))->toHaveCount(1)
        ->and(Rooms::message($a, (string) $received->messageId)->extraction()?->toArray())->toMatchArray(['status' => 'read'])
        ->and(array_column(People::events($a, 'room.message_screened'), 'aggregate_id'))->toBe([$received->messageId]);
});

it('job vyčerpal pokusy: zpráva se uloží jako nepřečtená a tah ji dostane s textem a příznakem', function () {
    $a = Companies::create('Hájek instalatérství');
    $fake = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    $received = pendingSms($a, 'Pošlete mi ceník.');

    screenJob($a, $received)->failed(new RuntimeException('Databáze neodpovídá.'));
    Turns::run($a, (string) $received->roomId);

    $input = json_decode(Turns::inputsOf(screenPrompts($fake, Prompt::PURPOSE_TURN)[0]), true)[0];
    expect(screenPrompts($fake, ModelQuarantine::PURPOSE))->toBe([])
        ->and($input)->toMatchArray(['body' => 'Pošlete mi ceník.', 'quarantine' => ['status' => 'failed']])
        ->and(People::events($a, 'room.message_screened'))->toHaveCount(1);
});

it('čekající zpráva se v historii jiného čtení bere jako nepřečtená', function () {
    $a = Companies::create('Hájek instalatérství');
    FakeModel::swap([]);
    $received = pendingSms($a, 'Kape mi baterie.');

    expect(Rooms::message($a, (string) $received->messageId)->extraction()?->toArray())->toBe(['status' => 'failed']);
});

it('job jde do fronty assistant a jeho pokusy se vejdou do lhůty karantény', function () {
    $job = new ScreenInboundMessage((string) Str::uuid7(), (string) Str::uuid7());
    [$maxExceptions] = (new ReflectionClass($job))->getAttributes(MaxExceptions::class);
    $assistant = config('queue.workers.queues.assistant');
    // Nejdelší řetěz pokusů: každý doběhne až po `retry_after` (pád workeru) a mezi nimi čeká backoff fronty.
    $longest = ScreenInboundMessage::TRIES * config('queue.connections.database.retry_after') + array_sum($assistant['backoff']);

    expect($job->queue)->toBe('assistant')
        ->and($job->tries)->toBe(ScreenInboundMessage::TRIES)
        ->and($maxExceptions->getArguments())->toBe([ScreenInboundMessage::TRIES])
        // Bez lhůty od zařazení: job, který čekal ve frontě, karanténu při převzetí zkusí (review #1766 L1).
        ->and(method_exists($job, 'retryUntil'))->toBeFalse()
        ->and($longest)->toBeLessThan(ScreenInboundMessage::DEADLINE_MINUTES * 60);
});

/** Zpráva čeká na karanténu už `$minutes` minut. */
function waitingSince(Company $company, ReceivedMessage $received, int $minutes): void
{
    Rooms::writtenAt($company, $received, now()->subMinutes($minutes)->toIso8601ZuluString('microsecond'));
}

it('dočištění uloží zprávu čekající déle než lhůta jako nepřečtenou a místnost dostane tah, mladší zpráva čeká dál', function () {
    Queue::fake();
    FakeModel::swap([]);
    $a = Companies::create('Hájek instalatérství');
    Turns::drainEvents();
    $old = pendingSms($a, 'Kape mi baterie.');
    $young = app(Inbox::class)->receive($a->id, new IncomingMessage('sms', 'vonage', (string) Str::uuid7(), 'Jsem doma od pěti.', senderAddress: '+420731000999'));
    waitingSince($a, $old, ScreenInboundMessage::DEADLINE_MINUTES + 1);
    waitingSince($a, $young, ScreenInboundMessage::DEADLINE_MINUTES - 1);

    $this->artisan('rooms:stale-quarantine')->assertSuccessful();
    Turns::drainEvents();

    expect(Rooms::message($a, (string) $old->messageId)->quarantine)->toBe(['status' => 'failed'])
        ->and(Rooms::message($a, (string) $young->messageId)->quarantine)->toBe(Extraction::PENDING)
        ->and(array_column(People::events($a, 'room.message_screened'), 'aggregate_id'))->toBe([$old->messageId]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $old->roomId);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $young->roomId);
});

it('po dočištění se odblokuje i zpráva za čekající', function () {
    $a = Companies::create('Hájek instalatérství');
    $fake = FakeModel::swap([QuarantineReplies::read(), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    $stuck = pendingSms($a, 'Kape mi baterie.');
    waitingSince($a, $stuck, ScreenInboundMessage::DEADLINE_MINUTES + 1);
    Rooms::sms($a, SCREEN_PHONE, 'A ještě ten kohoutek.');
    Turns::run($a, (string) $stuck->roomId);
    $blocked = Turns::all($a);

    $this->artisan('rooms:stale-quarantine')->assertSuccessful();
    Turns::run($a, (string) $stuck->roomId);

    $inputs = json_decode(Turns::inputsOf(screenPrompts($fake, Prompt::PURPOSE_TURN)[0]), true);
    expect($blocked)->toBe([])
        ->and(array_column($inputs, 'body'))->toBe(['Kape mi baterie.', 'A ještě ten kohoutek.'])
        ->and(array_column(array_column($inputs, 'quarantine'), 'status'))->toBe(['failed', 'read']);
});

it('pozdní výsledek jobu po dočištění nic nepřepíše a druhou událost nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    $received = pendingSms($a, 'Kape mi baterie.');
    waitingSince($a, $received, ScreenInboundMessage::DEADLINE_MINUTES + 1);
    // Dočištění proběhne, zatímco job čeká na odpověď modelu.
    $fake = FakeModel::swap([function () {
        $this->artisan('rooms:stale-quarantine')->assertSuccessful();

        return QuarantineReplies::read();
    }]);

    app()->call([screenJob($a, $received), 'handle']);
    app()->call([screenJob($a, $received), 'handle']);

    expect(screenPrompts($fake, ModelQuarantine::PURPOSE))->toHaveCount(1)
        ->and(Rooms::message($a, (string) $received->messageId)->quarantine)->toBe(['status' => 'failed'])
        ->and(People::events($a, 'room.message_screened'))->toHaveCount(1);
});

it('úklid jobu ani dočištění přečtenou zprávu nepřepíše a druhou událost nezapíše', function () {
    $a = Companies::create('Hájek instalatérství');
    FakeModel::swap([QuarantineReplies::read()]);
    $received = pendingSms($a, 'Kape mi baterie.');
    app()->call([screenJob($a, $received), 'handle']);
    waitingSince($a, $received, ScreenInboundMessage::DEADLINE_MINUTES + 1);

    screenJob($a, $received)->failed(new RuntimeException('Pozdní úklid.'));
    $this->artisan('rooms:stale-quarantine')->assertSuccessful();

    expect(Rooms::message($a, (string) $received->messageId)->extraction()?->toArray())->toMatchArray(['status' => 'read'])
        ->and(People::events($a, 'room.message_screened'))->toHaveCount(1);
});

it('když úklid jobu selže, nahlásí to kriticky a zprávu nechá dočištění', function () {
    $a = Companies::create('Hájek instalatérství');
    Log::spy();

    // Zpráva, kterou akce nenajde: zápis nepřečtené zprávy selže.
    (new ScreenInboundMessage($a->id, (string) Str::uuid7()))->failed(new RuntimeException('Databáze neodpovídá.'));

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message) => str_contains($message, 'dočištění'));
});

it('v místnosti „mluvím jen já“ vznikne podnět jednou: u výlohy z příjmu, u SMS až po karanténě', function () {
    Queue::fake();
    FakeModel::swap([QuarantineReplies::read()]);
    $a = Companies::create('Hájek instalatérství');
    $customer = People::create($a, 'Jana Nováková', SCREEN_PHONE);
    Outbound::silent($a, $customer);
    app(EventConsumers::class)->run();
    $cues = fn () => CompanyContext::run($a->id, fn () => AssistantCue::query()->count());

    Rooms::receive($a, new IncomingMessage('storefront', 'storefront', 'web-1', 'Kolik stojí oprava?', senderPersonId: $customer));
    Turns::drainEvents();
    $afterStorefront = $cues();
    $sms = pendingSms($a, 'Kape mi baterie.');
    Turns::drainEvents();
    $beforeScreening = $cues();
    app()->call([Queue::pushed(ScreenInboundMessage::class)->sole(), 'handle']);
    Turns::drainEvents();

    expect([$afterStorefront, $beforeScreening, $cues()])->toBe([1, 1, 2])
        ->and($sms->duplicate)->toBeFalse();
});
