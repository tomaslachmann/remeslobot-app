<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SendOverInitiatedLimit\SendOverInitiatedLimitCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\MessageApproval;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Rules;

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function settleLimitOverride(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

function limitOverrideScene(string $channel = 'sms', ?Consent $consent = null): array
{
    $company = Companies::create('Hájek podlahy');
    $user = Proposals::tradesman($company);
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, $channel);
    if ($consent === Consent::Agreement) {
        Rules::written($company, 'autonomy', 'company', $company->id, ['level' => 'act', 'topic' => 'messages']);
    }
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, consent: $consent)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-03 10:01');
    settleLimitOverride();
    [$question] = Outbound::proposals($company);
    expect(Outbound::proposals($company))->toHaveCount(1);
    expect($question->payload)->toMatchArray(['kind' => 'initiated_limit', 'limit' => 3]);
    expect($question->payload['withdrawal']['attempt'])->toBe(1);
    $message = Outbound::message($company, $question->payload['withdrawal']['message_id']);
    expect($question->payload['withdrawal']['text'])->toBe($message->body);
    expect($message->status)->toBe(OutboundStatus::Withdrawn)->and($message->status_reason)->toBe('initiated_limit');

    return [$company, $user, $question, $message];
}

/** Stav zprávy, který běžný průběh s touto kartou nevytvoří: hlídače akce se musí chytit samy. */
function rewriteLimitMessage(string $messageId, array $columns): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)->update($columns);
}

it('volba poslat i tak je pro jednu zprávu a dvojí kliknutí ji odešle jen jednou', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    [$open] = CompanyContext::run($company->id, fn () => app(DomainProposals::class)->waiting());
    expect($open->options->choices)->toBe([['option' => 'send_anyway'], ['option' => 'do_not_send']])
        ->and(Outbound::sms())->toHaveCount(3);

    $answer = ['option' => 'send_anyway'];
    $first = Proposals::answer($company, $user, $question->id, $answer, key: 'tap');
    $replay = Proposals::answer($company, $user, $question->id, $answer, key: 'tap');
    $second = Proposals::answer($company, $user, $question->id, $answer, key: 'another-tap');
    expect($first->ok())->toBeTrue()
        ->and($replay->invocationId)->toBe($first->invocationId)
        ->and($second->data['code'])->toBe('already_decided')
        ->and(Outbound::sms())->toHaveCount(3);

    settleLimitOverride();
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Queued);
    Outbound::dispatch('2026-11-03 10:03');
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:04');
    expect(Outbound::sms())->toHaveCount(4)
        ->and(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($company, $message->id)->attempt)->toBe(2)
        ->and(Outbound::message($company, $message->id)->limit_waiver)->toBeNull()
        ->and(collect(Outbound::outgoing($company, $message->room_id))->where('status', OutboundStatus::Withdrawn))->toHaveCount(1)
        ->and(Outbound::proposals($company))->toHaveCount(1);
});

// Zprávu teď pouští řemeslník, ne dohoda, která ji pustila poprvé (review #2567).
it('zprávu pustila dohoda, zastavil ji strop a řemeslník dohodu změnil: po „Poslat i tak“ odejde, jen zákaz ji drží', function (string $kind, array $params, OutboundStatus $status) {
    [$company, $user, $question, $message] = limitOverrideScene(consent: Consent::Agreement);
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($message->room_id));
    Rules::written($company, $kind, 'person', $person, $params);

    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:03');

    expect(Outbound::message($company, $message->id)->status)->toBe($status);
})->with([
    '„u zpráv se ptej“' => ['autonomy', ['level' => 'ask', 'topic' => 'messages'], OutboundStatus::Sent],
    '„sama mu nepiš“' => ['never_initiate', ['forbids' => true], OutboundStatus::Withdrawn],
]);

it('neposílat a textové potvrzení zavřou otázku bez odeslání', function (array $answer) {
    [$company, $user, $question, $message] = limitOverrideScene();

    expect(Proposals::answer($company, $user, $question->id, $answer)->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:03');

    expect(Proposals::load($company, $question->id)->status)->toBe(ProposalStatus::Answered)
        ->and(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Outbound::sms())->toHaveCount(3);
})->with([
    'Neposílat' => [['option' => 'do_not_send']],
    'Dobře. ze starého mobilu' => [['text' => 'Dobře.']],
    'výslovný text místo strukturované volby' => [['text' => 'Poslat i tak']],
]);

it('staré oznámení bez zprávy nemůže odeslat žádnou zprávu', function () {
    [$company, $user, , $message] = limitOverrideScene();
    $legacy = app(DomainProposals::class)->raise(Actor::assistant($company->id), new RaiseProposal(
        'question', 'room', $message->room_id,
        ['kind' => 'initiated_limit', 'local_date' => '2026-11-02', 'limit' => 3],
        'legacy-limit',
        about: About::card(),
    ))->data['proposal_id'];

    expect(Proposals::answer($company, $user, $legacy, ['option' => 'send_anyway'])->data['code'])->toBe('invalid_answer')
        ->and(Proposals::answer($company, $user, $legacy, ['text' => 'Dobře.'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:03');
    expect(Outbound::sms())->toHaveCount(3);
});

it('tiché hodiny podrží schválený pokus, výjimka platí až při převzetí', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    Outbound::at('2026-11-03 20:00');
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    // Nový pokus má okno na vrácení (#752): dispečer se na něj podívá až po jeho konci.
    Outbound::dispatch('2026-11-03 20:01');

    $waiting = Outbound::message($company, $message->id);
    expect($waiting->status)->toBe(OutboundStatus::Queued)
        ->and($waiting->held_until?->equalTo(Outbound::at('2026-11-04 08:00')))->toBeTrue()
        ->and($waiting->limit_waiver)->toBe('initiated_limit')
        ->and(Outbound::sms())->toHaveCount(3);

    Outbound::dispatch();
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(4);
});

it('nový pokus po souhlasu se stropem nenese starý `held_until`', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    rewriteLimitMessage($message->id, ['held_until' => '2026-11-03 09:30:00+01']);
    Outbound::at('2026-11-03 10:10');
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();

    expect(Outbound::message($company, $message->id))->status->toBe(OutboundStatus::Queued)->held_until->toBeNull();
});

it('souhlas se stropem nenahrazuje přeověření ani kontrolu stáří', function (string $channel, string $dispatchAt, string $reason) {
    [$company, $user, $question, $message] = limitOverrideScene($channel);
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    if ($reason === 'test_paid') {
        PaidRecheck::$paid = [$message->id];
    }

    Outbound::dispatch($dispatchAt);

    $withdrawn = Outbound::message($company, $message->id);
    expect($withdrawn->status)->toBe(OutboundStatus::Withdrawn)
        ->and($withdrawn->status_reason)->toBe($reason)
        ->and($withdrawn->limit_waiver)->toBeNull()
        ->and($withdrawn->attempt)->toBe(2);
})->with([
    'přeověření' => ['sms', '2026-11-03 10:03', 'test_paid'],
    'stáří e-mailu' => ['email', '2026-11-04 10:03', 'expired'],
]);

it('přímá akce bez odpovědi a akce v cizí firmě zprávu nezařadí', function () {
    [$company, , $question, $message] = limitOverrideScene();
    $action = new RequeueOverInitiatedLimit($message->id, $message->attempt, $question->id);
    expect(CompanyActions::run($company, $action)->data['code'])->toBe('not_approved')
        ->and(fn () => CompanyActions::run(Companies::create('Novák instalace'), $action))->toThrow(ModelNotFoundException::class);
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Withdrawn);
});

it('přímá akce: zodpovězená karta neodblokuje jinou staženou zprávu', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    $other = collect(Outbound::outgoing($company, $message->room_id))->first(fn ($candidate) => $candidate->status === OutboundStatus::Withdrawn && $candidate->id !== $message->id);

    $result = CompanyActions::run($company, new RequeueOverInitiatedLimit($other->id, $other->attempt, $question->id));

    expect($result->data['code'])->toBe('not_approved')
        ->and(Outbound::message($company, $other->id))->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe(1);
});

it('přímá akce: karta staršího pokusu neodblokuje nové stažení téže zprávy', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    rewriteLimitMessage($message->id, ['attempt' => 2]);

    $result = CompanyActions::run($company, new RequeueOverInitiatedLimit($message->id, 2, $question->id));

    expect($result->data['code'])->toBe('not_approved')
        ->and(Outbound::message($company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe(2);
});

it('přímá akce: souhlas k pokusu nezařadí zprávu, která už na rozhodnutí o stropu nečeká', function (array $columns) {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    rewriteLimitMessage($message->id, $columns);

    $result = CompanyActions::run($company, new RequeueOverInitiatedLimit($message->id, 1, $question->id));

    expect($result->data['code'])->toBe('not_resendable')
        ->and(Outbound::message($company, $message->id)->limit_waiver)->toBeNull()
        ->and(Outbound::message($company, $message->id)->attempt)->toBe($columns['attempt'] ?? 1);
})->with([
    'jiný stav' => [['status' => 'queued']],
    'jiný důvod stažení' => [['status_reason' => 'test_paid']],
    'novější pokus' => [['attempt' => 2]],
]);

it('další den založí otázku až nové stažení, stažená stará karta dál odkazuje na svou zprávu', function () {
    [$company, , $question, $message] = limitOverrideScene();
    Outbound::dispatch('2026-11-04 10:00');
    settleLimitOverride();
    expect(Outbound::proposals($company))->toHaveCount(1);

    foreach (range(1, 4) as $ignored) {
        Outbound::send($company, $message->room_id, new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-04 10:03');
    settleLimitOverride();
    [$old, $new] = Outbound::proposals($company);

    expect($old->id)->toBe($question->id)
        ->and($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($old->payload['withdrawal']['message_id'])->toBe($message->id)
        ->and($new->payload['local_date'])->toBe('2026-11-04')
        ->and($new->payload['withdrawal']['message_id'])->not->toBe($message->id);
});

it('po odpovědi dostane další stažení téhož dne vlastní kartu, otevřená karta další nezaloží a opakované zpracování ji nezdvojí', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:03');
    settleLimitOverride();
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($company))->toHaveCount(1);

    $next = Outbound::queued($company, Outbound::send($company, $message->room_id, new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:10');
    settleLimitOverride();
    [, $card] = Outbound::proposals($company);
    expect(Outbound::proposals($company))->toHaveCount(2)
        ->and($card->payload['withdrawal'])->toEqual(['message_id' => $next->id, 'attempt' => 1, 'text' => $next->body, 'channel' => $next->channel]);

    Outbound::send($company, $message->room_id, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-03 10:20');
    settleLimitOverride();
    expect(Outbound::proposals($company))->toHaveCount(2);

    expect(Proposals::answer($company, $user, $card->id, ['option' => 'do_not_send'])->ok())->toBeTrue();
    CompanyContext::run($company->id, fn () => DB::transaction(fn () => app(LimitQuestion::class)->ask(Outbound::message($company, $next->id), 1, 'initiated_limit', '2026-11-03')));
    expect(Outbound::proposals($company))->toHaveCount(2);
});

it('strop, přeověření, „Poslat i tak?“ a znovu strop: zpráva dostane novou kartu a po souhlasu odejde', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    PaidRecheck::$paid = [$message->id];
    Outbound::dispatch('2026-11-03 10:03');
    settleLimitOverride();
    [, $resend] = Outbound::proposals($company);
    expect(Outbound::message($company, $message->id)->status_reason)->toBe('test_paid')
        ->and($resend->type)->toBe('approval');
    Outbound::backdateCustomerMessages($message->room_id, '2026-11-03 09:59:00+01');

    expect(Proposals::answer($company, $user, $resend->id, ['decision' => 'approve'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:04');
    settleLimitOverride();
    [, , $card] = Outbound::proposals($company);
    expect(Outbound::message($company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')->attempt->toBe(3)
        ->and($card->payload['withdrawal'])->toEqual(['message_id' => $message->id, 'attempt' => 3, 'text' => $message->body, 'channel' => $message->channel]);

    expect(Proposals::answer($company, $user, $card->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:05');
    settleLimitOverride();
    $sent = Outbound::message($company, $message->id);
    expect($sent->status)->toBe(OutboundStatus::Sent)
        ->and($sent->attempt)->toBe(4)
        ->and($sent->confirmed_at)->not->toBeNull()
        ->and($sent->limit_waiver)->toBeNull()
        ->and(Outbound::sms())->toHaveCount(4)
        ->and(Outbound::proposals($company))->toHaveCount(3);
});

/**
 * Řetězec z ticketu #685 až po druhou kartu stropu: strop → „Poslat i tak“ → zákazník napsal a
 * přeověření zprávu stáhlo → „Poslat i tak?“ (`confirmed_at`) → znovu strop.
 */
function limitCardAfterConfirmation(): array
{
    [$company, $user, $question, $message] = limitOverrideScene();
    $customer = ['room' => $message->room_id, 'input' => '', 'person' => (string) Outbound::roomPerson($company, $message->room_id)];
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::write($company, $customer, 'sms');
    Outbound::dispatch('2026-11-03 10:03');
    settleLimitOverride();
    [, $resend] = Outbound::proposals($company);
    expect(Outbound::message($company, $message->id)->status_reason)->toBe('customer_wrote');
    Outbound::backdateCustomerMessages($message->room_id, '2026-11-03 10:02:00+01');
    expect(Proposals::answer($company, $user, $resend->id, ['decision' => 'approve'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:04');
    settleLimitOverride();
    [, , $card] = Outbound::proposals($company);
    expect(Outbound::message($company, $message->id)->status_reason)->toBe('initiated_limit')
        ->and(Outbound::message($company, $message->id)->confirmed_at)->not->toBeNull()
        ->and($card->payload['withdrawal']['attempt'])->toBe(3);

    return [$company, $user, $card, $message, $customer];
}

it('zákazník napsal před souhlasem: starší událost potvrzenou zprávu nezastaví', function () {
    [$company, $user, $card, $message] = limitCardAfterConfirmation();

    expect(Proposals::answer($company, $user, $card->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:05');

    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(4);
});

it('zákazník napsal po souhlasu: potvrzená zpráva neodejde bez nové otázky', function () {
    [$company, $user, $card, $message, $customer] = limitCardAfterConfirmation();
    Outbound::write($company, $customer, 'sms');

    expect(Proposals::answer($company, $user, $card->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:05');
    settleLimitOverride();

    $stopped = Outbound::message($company, $message->id);
    $asked = array_values(array_filter(Outbound::proposals($company), fn ($proposal) => $proposal->status === ProposalStatus::Pending));
    expect($stopped->status)->toBe(OutboundStatus::Withdrawn)
        ->and($stopped->status_reason)->toBe('customer_wrote')
        ->and($stopped->attempt)->toBe(4)
        ->and(Outbound::sms())->toHaveCount(3)
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]->payload['command']['input'])->toMatchArray(['message_id' => $message->id, 'reason' => 'customer_wrote']);
});

it('zákazník napíše mezi klepnutím a provedením souhlasu: zpráva neodejde a přijde znovu karta', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    $customer = ['room' => $message->room_id, 'input' => '', 'person' => (string) Outbound::roomPerson($company, $message->room_id)];
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    settleLimitOverride();
    Outbound::write($company, $customer, 'sms');
    Outbound::dispatch('2026-11-03 10:03');
    settleLimitOverride();
    [, $resend] = Outbound::proposals($company);
    Outbound::backdateCustomerMessages($message->room_id, '2026-11-03 10:02:00+01');

    // Klepnutí v 11:00, zákazník v 11:02, worker souhlas provede až v 11:05.
    Outbound::at('2026-11-03 11:00');
    expect(Proposals::answer($company, $user, $resend->id, ['decision' => 'approve'])->ok())->toBeTrue();
    $late = Outbound::write($company, $customer, 'sms');
    rewriteLimitMessage($late, ['created_at' => '2026-11-03 11:02:00+01']);
    Outbound::at('2026-11-03 11:05');
    settleLimitOverride();
    Outbound::dispatch('2026-11-03 11:06');
    settleLimitOverride();

    $stopped = Outbound::message($company, $message->id);
    $asked = array_values(array_filter(Outbound::proposals($company), fn ($proposal) => $proposal->status === ProposalStatus::Pending));
    expect($stopped->status)->toBe(OutboundStatus::Withdrawn)
        ->and($stopped->status_reason)->toBe('customer_wrote')
        ->and($stopped->confirmed_at?->toIso8601ZuluString())->toBe('2026-11-03T10:00:00Z')
        ->and(Outbound::sms())->toHaveCount(3)
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]->payload['command']['input'])->toMatchArray(['message_id' => $message->id, 'reason' => 'customer_wrote']);
});

it('karta z dalšího dne nahradí otevřenou včerejší a včerejší zpráva už odejít nemůže', function () {
    [$company, $user, $yesterday, $old] = limitOverrideScene();
    Outbound::at('2026-11-04 10:00');
    foreach (range(1, 4) as $ignored) {
        expect(Outbound::send($company, $old->room_id, new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-04 10:01');
    settleLimitOverride();

    $open = array_values(array_filter(Outbound::proposals($company), fn ($proposal) => $proposal->status === ProposalStatus::Pending));
    $withdrawn = Outbound::message($company, $open[0]->payload['withdrawal']['message_id']);
    expect($open)->toHaveCount(1)
        ->and($open[0]->id)->not->toBe($yesterday->id)
        ->and($open[0]->payload)->toMatchArray(['kind' => 'initiated_limit', 'local_date' => '2026-11-04'])
        ->and($withdrawn->id)->not->toBe($old->id)
        ->and($open[0]->payload['withdrawal']['text'])->toBe($withdrawn->body)
        ->and(Proposals::load($company, $yesterday->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::answer($company, $user, $yesterday->id, ['option' => 'send_anyway'])->ok())->toBeFalse();

    settleLimitOverride();
    Outbound::dispatch('2026-11-04 10:03');
    expect(Outbound::message($company, $old->id))->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe(1)
        ->and(Outbound::sms())->toHaveCount(6);
});

it('další stažení téhož dne otevřenou kartu nenahradí a karta míří dál na svou zprávu', function () {
    [$company, , $question, $message] = limitOverrideScene();
    expect(Outbound::send($company, $message->room_id, new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    Outbound::dispatch('2026-11-03 10:02');
    settleLimitOverride();

    $proposals = Outbound::proposals($company);
    expect($proposals)->toHaveCount(1)
        ->and($proposals[0]->id)->toBe($question->id)
        ->and($proposals[0]->status)->toBe(ProposalStatus::Pending)
        ->and($proposals[0]->payload['withdrawal']['message_id'])->toBe($message->id);
});

it('obsah karty s prázdným textem zprávy neprojde', function () {
    [$company, , , $message] = limitOverrideScene();
    $raise = fn (array $withdrawal, string $key) => app(DomainProposals::class)->raise(Actor::assistant($company->id), new RaiseProposal(
        'question', 'room', $message->room_id,
        ['kind' => 'initiated_limit', 'local_date' => '2026-11-02', 'limit' => 3, 'withdrawal' => ['message_id' => $message->id, 'attempt' => 1, ...$withdrawal]],
        $key,
        about: About::card(),
    ));

    expect($raise(['text' => '  '], 'blank-text')->data['code'])->toBe('invalid_payload')
        ->and($raise([], 'card-before-685')->ok())->toBeTrue();
});

it('sdílená kontrola souhlasu pustí jen návrh daného typu a najde ho i v původní místnosti', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    expect(Proposals::answer($company, $user, $question->id, ['option' => 'send_anyway'])->ok())->toBeTrue();
    $moved = new RoomMessage(['room_id' => (string) Str::uuid7()]);
    $moved->origin_room_id = $message->room_id;

    $input = fn (RoomMessage $at, string $type): ?array => CompanyContext::run($company->id, fn () => MessageApproval::input($at, $question->id, SendOverInitiatedLimitCommand::NAME, $type));

    expect($input($message, 'question'))->toBe(['message_id' => $message->id, 'attempt' => 1])
        ->and($input($moved, 'question'))->toBe(['message_id' => $message->id, 'attempt' => 1])
        ->and($input($message, 'approval'))->toBeNull();
});

it('dva telefony souběžně potvrdí jen jeden pokus', function () {
    [$company, $user, $question, $message] = limitOverrideScene();
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        $owner->select('select id from proposals where id = ? for update', [$question->id]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'limit_override_test'");
            $result = app(App\Domain\Proposals\Proposals::class)->answer(
                App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $argv[3], ['option' => 'send_anyway'], $argv[4],
            );
            echo $result->outcome->value;
            PHP;
        foreach (['phone-one', 'phone-two'] as $key) {
            $processes[] = AppProcess::start($script, [$company->id, $user, $question->id, $key]);
        }
        AppProcess::waitUntilBlocked('limit_override_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = trim($process->getOutput());
    }
    sort($outcomes);
    expect($outcomes)->toBe(['ok', 'rejected']);

    settleLimitOverride();
    Outbound::dispatch('2026-11-03 10:03');
    Outbound::dispatch('2026-11-03 10:04');
    expect(Outbound::sms())->toHaveCount(4)
        ->and(Outbound::message($company, $message->id)->attempt)->toBe(2);
});
