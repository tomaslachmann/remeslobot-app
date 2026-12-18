<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeTradesmanSalutation\ProposeTradesmanSalutationTool;
use App\Domain\Company\Membership;
use App\Domain\Proposals\Commands\SetTradesmanSalutation\SetTradesmanSalutationCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Oslovení v rozhovoru z věty „říkej mi Pepo“ (#1651, UC-3): Bára ho navrhne nástrojem `propose_tradesman_salutation` a zapíše ho
 * až souhlas na kartě (`set_tradesman_salutation` → `SetTradesmanSalutation`); další tah řemeslníka ho dostane jeho slovy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „říkej mi Pepo“ | karta „Oslovovat v rozhovoru „Pepa“?“; po souhlasu má člen oslovení, před ním ne; další tah ho nese |
 * | karta odmítnutá | oslovení zůstane prázdné |
 * | prázdné oslovení nebo řídicí znak | karta nevznikne a model ví proč |
 * | schválí člen, který není vlastník | uloží se jemu, kolega a jeho tah beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->propose = function (string $salutation) {
        $model = TradesmanTurns::ask($this->scene, 'Říkej mi Pepo.', [Reply::withToolCall(ProposeTradesmanSalutationTool::NAME, ['salutation' => $salutation], id: 'call_salutation'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTradesmanSalutationCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->stored = fn (string $userId): ?string => CompanyContext::run($this->scene->company->id, fn () => Membership::salutationOf($userId));
    $this->answer = function (string $decision): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    /** Zda další tah řemeslníka nese oslovení (a které). */
    $this->nextTurn = fn (): string => json_encode(TradesmanTurns::ask($this->scene, 'Ahoj.', [Reply::withText('Ahoj.')])->prompts()[0], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
});

afterEach(fn () => Turns::repairInserts());

it('„říkej mi Pepo“: karta, po souhlasu má člen oslovení a další tah ho nese jeho slovy', function () {
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague, 'member');
    expect(($this->stored)($this->scene->workerId))->toBeNull()->and(($this->nextTurn)())->not->toContain('\\"tradesman_salutation\\"');

    [, $error] = ($this->propose)('Pepa');
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Oslovovat v rozhovoru „Pepa“?')
        ->and($card['payload']['command'])->toEqual(['type' => SetTradesmanSalutationCommand::NAME, 'input' => ['salutation' => 'Pepa']])
        ->and(($this->stored)($this->scene->workerId))->toBeNull();

    ($this->answer)('approve');

    expect(($this->stored)($this->scene->workerId))->toBe('Pepa')
        ->and(($this->stored)($colleague->id))->toBeNull()
        ->and(($this->nextTurn)())->toContain('\\"tradesman_salutation\\": \\"Pepa\\"')->toContain('\\"tradesman_name\\"');
});

it('odmítnutá karta oslovení nezmění', function () {
    ($this->propose)('Pepa');

    ($this->answer)('decline');

    expect(($this->stored)($this->scene->workerId))->toBeNull()
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('prázdné oslovení a řídicí znak kartu nezaloží', function (string $salutation) {
    [$text, $error] = ($this->propose)($salutation);

    expect($error)->toBeTrue()->and($text)->not->toBe('')->and(($this->cards)())->toBe([]);
})->with(['prázdné' => [' '], 'řídicí znak' => ["Pepa\x07"]]);
