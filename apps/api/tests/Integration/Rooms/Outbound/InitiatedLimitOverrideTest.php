<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function settleLimitOverride(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

function limitOverrideScene(string $channel = 'sms'): array
{
    $company = Companies::create('Hájek podlahy');
    $user = Proposals::tradesman($company);
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, $channel);
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-03 10:01');
    settleLimitOverride();
    [$question] = Outbound::proposals($company);
    expect(Outbound::proposals($company))->toHaveCount(1);
    expect($question->payload)->toMatchArray(['kind' => 'initiated_limit', 'limit' => 3]);
    expect($question->payload['withdrawal']['attempt'])->toBe(1);
    $message = Outbound::message($company, $question->payload['withdrawal']['message_id']);
    expect($message->status)->toBe(OutboundStatus::Withdrawn)->and($message->status_reason)->toBe('initiated_limit');

    return [$company, $user, $question, $message];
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
        ->and(Outbound::message($company, $message->id)->initiated_limit_override)->toBeFalse()
        ->and(collect(Outbound::outgoing($company, $message->room_id))->where('status', OutboundStatus::Withdrawn))->toHaveCount(1)
        ->and(Outbound::proposals($company))->toHaveCount(1);
});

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
    Outbound::dispatch();

    $waiting = Outbound::message($company, $message->id);
    expect($waiting->status)->toBe(OutboundStatus::Queued)
        ->and($waiting->held_until?->equalTo(Outbound::at('2026-11-04 08:00')))->toBeTrue()
        ->and($waiting->initiated_limit_override)->toBeTrue()
        ->and(Outbound::sms())->toHaveCount(3);

    Outbound::dispatch();
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(4);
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
        ->and($withdrawn->initiated_limit_override)->toBeFalse()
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

it('další den založí otázku až nové stažení, stará otázka dál odkazuje na svou zprávu', function () {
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
        ->and($old->payload['withdrawal']['message_id'])->toBe($message->id)
        ->and($new->payload['local_date'])->toBe('2026-11-04')
        ->and($new->payload['withdrawal']['message_id'])->not->toBe($message->id);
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
