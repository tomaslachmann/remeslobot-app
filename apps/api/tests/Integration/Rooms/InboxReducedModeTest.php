<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quarantine\QuarantineReplies;
use Tests\Support\Rooms;
use Tests\Support\Subscriptions;

/*
 * Karanténa v úsporném režimu a nad tvrdým stropem útraty (#1136, šev 1 a 3, fake model a počet volání): příchozí
 * zpráva z mailu, SMS a sdílení model nevolá, uloží se jako nepřečtená a tah zákazníka nad ní model nevolá taky
 * (`ReducedModeSkip`, #1121), takže zprávu dostane řemeslník předáním. Pod tvrdým stropem karanténa beze změny.
 * Kurz 20 Kč/USD.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    // Skutečná karanténa s fake modelem místo pevné z `TestCase`.
    app()->bind(Quarantine::class, ModelQuarantine::class);
});

afterEach(fn () => Turns::repairInserts());

const REDUCED_INBOX_PHONE = '+420777123456';

const REDUCED_INBOX_BODY = 'Kape mi baterie, šlo by to ve čtvrtek?';

/** Příchozí zpráva kanálu s karanténou. */
function reducedInboxReceive(Company $company, string $channel): ReceivedMessage
{
    return match ($channel) {
        'sms' => Rooms::sms($company, REDUCED_INBOX_PHONE, REDUCED_INBOX_BODY),
        'email' => Rooms::receive($company, new IncomingMessage('email', 'postmark', 'mail-1', REDUCED_INBOX_BODY, senderAddress: 'jana@example.cz')),
        'share' => Rooms::receive(
            $company,
            new IncomingMessage('share', 'app', 'share-1', REDUCED_INBOX_BODY, senderPersonId: People::create($company, 'Jana Nováková', '+420 731 000 111'), authorKind: AuthorKind::Tradesman),
            Actor::tradesman($company->id, (string) Str::uuid7()),
        ),
    };
}

it('v úsporném režimu s jakýmkoli důvodem karanténa model nevolá a zpráva se uloží jako nepřečtená', function (string $reason, bool $payments, string $channel) {
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments($payments);
    CompanyActions::run($a, SwitchReducedMode::enter($reason));
    $model = FakeModel::swap([]);

    $received = reducedInboxReceive($a, $channel);

    $message = Rooms::message($a, (string) $received->messageId);
    expect($model->prompts())->toBe([])
        ->and($message->body)->toBe(REDUCED_INBOX_BODY)
        ->and($message->extraction()?->toArray())->toBe(['status' => 'failed']);
})->with([
    [HardCapReason::NAME, false],
    [TrialEndReason::NAME, true],
    [PaymentFailedReason::NAME, true],
])->with(['sms', 'email', 'share']);

it('nad tvrdým stropem ještě bez přepnutí do úsporného režimu karanténa model nevolá', function (string $channel) {
    $a = Companies::create('Hájek instalatérství');
    CompanySpends::spentToday($a, 300);
    $model = FakeModel::swap([]);

    $received = reducedInboxReceive($a, $channel);

    $message = Rooms::message($a, (string) $received->messageId);
    expect($model->prompts())->toBe([])
        ->and($message->body)->toBe(REDUCED_INBOX_BODY)
        ->and($message->extraction()?->toArray())->toBe(['status' => 'failed']);
})->with(['sms', 'email', 'share']);

// Karanténa se vynechá právě tam, kde zprávu zpracuje tah, který sám model nevolá (orchestrátor 17. 11. 2026). Zprávu
// ze všech tří kanálů s karanténou, i sdílenou řemeslníkem, zpracuje tah `customer` (zdroje `CustomerMode`), na který
// platí `ReducedModeSkip`.
it('zprávu z kanálu s karanténou v úsporném režimu i nad tvrdým stropem dostane řemeslník bez jediného volání modelu', function (Closure $limit, string $channel) {
    $a = Companies::create('Hájek instalatérství');
    $limit($a);
    $model = FakeModel::swap([]);

    $received = reducedInboxReceive($a, $channel);
    Turns::run($a, (string) $received->roomId);
    $turns = Turns::all($a);
    $turn = end($turns);

    expect($model->prompts())->toBe([])
        ->and(Rooms::message($a, (string) $received->messageId)->body)->toBe(REDUCED_INBOX_BODY)
        ->and($turn->mode)->toBe('customer')
        ->and($turn->last_input_id)->toBe($received->messageId)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'reduced_mode', customerNotified: true)]);
})->with([
    'úsporný režim' => [function (Company $company) {
        Subscriptions::payments();
        CompanyActions::run($company, SwitchReducedMode::enter(TrialEndReason::NAME));
    }],
    'nad tvrdým stropem' => [fn (Company $company) => CompanySpends::spentToday($company, 300)],
])->with(['sms', 'email', 'share']);

it('pod tvrdým stropem (i nad měkkým) a mimo úsporný režim karanténa přečte zprávu modelem', function (int $crowns) {
    $a = Companies::create('Hájek instalatérství');
    CompanySpends::spentToday($a, $crowns);
    $model = FakeModel::swap([QuarantineReplies::read()]);

    $sms = Rooms::sms($a, REDUCED_INBOX_PHONE, REDUCED_INBOX_BODY);

    expect(array_map(fn ($prompt) => $prompt->purpose, $model->prompts()))->toBe([ModelQuarantine::PURPOSE])
        ->and(Rooms::message($a, (string) $sms->messageId)->extraction()?->toArray())->toMatchArray(['status' => 'read', 'addresses' => ['Lipová 12, Brno']]);
})->with([0, 299]);

it('po návratu z úsporného režimu karanténa zase čte modelem', function () {
    $a = Companies::create('Hájek instalatérství');
    Subscriptions::payments();
    CompanyActions::run($a, SwitchReducedMode::enter(TrialEndReason::NAME));
    CompanyActions::run($a, SwitchReducedMode::leave(TrialEndReason::NAME));
    $model = FakeModel::swap([QuarantineReplies::read()]);

    $sms = Rooms::sms($a, REDUCED_INBOX_PHONE, REDUCED_INBOX_BODY);

    expect($model->prompts())->toHaveCount(1)
        ->and(Rooms::message($a, (string) $sms->messageId)->extraction()?->toArray())->toMatchArray(['status' => 'read']);
});
