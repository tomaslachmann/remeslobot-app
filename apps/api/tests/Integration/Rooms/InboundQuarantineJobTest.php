<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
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

it('job jde do fronty assistant, opakuje se do lhůty a výjimky má omezené', function () {
    $job = new ScreenInboundMessage((string) Str::uuid7(), (string) Str::uuid7());
    $attributes = (new ReflectionClass($job))->getAttributes(MaxExceptions::class);

    expect($job->queue)->toBe('assistant')
        ->and($attributes)->toHaveCount(1)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(9)->getTimestamp());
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
