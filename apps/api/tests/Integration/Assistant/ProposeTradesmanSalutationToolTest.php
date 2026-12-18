<?php

use App\Domain\Ai\FakeModel;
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
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Oslovení v rozhovoru z věty „říkej mi Pepo“ (#1651, UC-3): Bára ho navrhne nástrojem `propose_tradesman_salutation` a zapíše ho
 * až souhlas na kartě (`set_tradesman_salutation` → `SetTradesmanSalutation`); další tah řemeslníka ho dostane jeho slovy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „říkej mi Pepo“ | karta „Oslovovat v rozhovoru „Pepa“?“; po souhlasu má člen oslovení, před ním ne; další tah ho nese |
 * | karta odmítnutá | oslovení zůstane prázdné |
 * | prázdné oslovení | karta „Oslovovat v rozhovoru zase jménem?“; po souhlasu je oslovení zrušené (zpátky jméno účtu) |
 * | řídicí znak, nebo víc než 40 znaků | karta nevznikne a model ví proč |
 * | změna oslovení | událost `member.salutation_changed` s verzí, při stejné hodnotě žádná |
 * | schválí člen, který není vlastník | uloží se jemu, kolega a jeho tah beze změny; tah zákazníka oslovení nenese |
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
        ->and(($this->nextTurn)())->toContain('\\"tradesman_salutation\\": \\"Pepa\\"')->toContain('\\"tradesman_name\\"')
        ->and(array_column(CompanyActions::events($this->scene->company, 'member.salutation_changed'), 'payload'))->toBe([['version' => 2]]);

    // Oslovení patří jen členovi, který ho nastavil: tah kolegy ho nenese (L2), tah zákazníka také ne.
    $colleagueScene = new Appointments($this->scene->company, $colleague->id, $this->scene->customerId, $this->scene->jobId);
    $colleagueTurn = json_encode(TradesmanTurns::ask($colleagueScene, 'Ahoj.', [Reply::withText('Ahoj.')])->prompts()[0], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $room = (string) Rooms::sms($this->scene->company, '+420777123999', 'Děláte i podlahy?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $room);

    expect($colleagueTurn)->toContain('tradesman_name')->not->toContain('\\"tradesman_salutation\\"')
        ->and(json_encode($model->prompts()[0], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->not->toContain('\\"tradesman_salutation\\"');
});

it('prázdné oslovení ho zruší: zpátky jméno účtu, událost jednou, stejná hodnota žádnou', function () {
    ($this->propose)('Pepa');
    ($this->answer)('approve');
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTradesmanSalutationCommand::NAME])->orderBy('created_at', 'desc')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());

    [, $error] = ($this->propose)('');
    $card = collect(($this->cards)())->firstWhere('outcome', null) ?? throw new LogicException('Chybí čekající karta.');
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Oslovovat v rozhovoru zase jménem?')
        ->and(($this->stored)($this->scene->workerId))->toBeNull()
        ->and(($this->nextTurn)())->not->toContain('\\"tradesman_salutation\\"')
        ->and(array_column(CompanyActions::events($this->scene->company, 'member.salutation_changed'), 'payload'))->toBe([['version' => 2], ['version' => 3]]);
});

it('odmítnutá karta oslovení nezmění', function () {
    ($this->propose)('Pepa');

    ($this->answer)('decline');

    expect(($this->stored)($this->scene->workerId))->toBeNull()
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('řídicí znak a oslovení delší než 40 znaků kartu nezaloží', function (string $salutation) {
    [$text, $error] = ($this->propose)($salutation);

    expect($error)->toBeTrue()->and($text)->not->toBe('')->and(($this->cards)())->toBe([]);
})->with(['řídicí znak' => ["Pepa\x07"], 'přes strop' => [str_repeat('P', 41)]]);
