<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeTradesmanAddress\ProposeTradesmanAddressTool;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Commands\SetTradesmanAddress\SetTradesmanAddressCommand;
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
use Tests\Support\Rooms;

/*
 * Oslovení řemeslníka z rozhovoru (#1646, UC-3): Bára ho navrhne nástrojem `propose_tradesman_address` a zapíše ho až
 * souhlas na kartě (`set_tradesman_address` → `SetTradesmanAddress`); další tah řemeslníka ho už oslovuje podle toho.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „vykej mi“ | karta „Budeme si vykat?“; po souhlasu má člen vykání, před ním tykání |
 * | po souhlasu další tah | Bára řemeslníkovi vyká, texty aplikace se nemění |
 * | karta odmítnutá | oslovení zůstane |
 * | už tak nastavené | karta nevznikne a model ví proč |
 * | neplatná hodnota | karta nevznikne |
 * | člen, který není vlastník | jeho tah ho oslovuje podle jeho volby, ne podle vlastníka (obě strany) |
 * | tah zákazníka | řádek o oslovení řemeslníka je vlastníkův, volba člena ho nemění |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->propose = function (array $input) {
        $model = TradesmanTurns::ask($this->scene, 'Vykej mi.', [Reply::withToolCall(ProposeTradesmanAddressTool::NAME, $input, id: 'call_address'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();

        return [ReplyTurns::results($model)[0], $model];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTradesmanAddressCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->stored = fn (): TradesmanAddress => CompanyContext::run($this->scene->company->id, fn () => Membership::activeFor($this->scene->workerId)->address_form);
    $this->answer = function (string $decision): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('„vykej mi“: karta, po souhlasu člen vyká a další tah ho tak oslovuje', function () {
    expect(($this->stored)())->toBe(TradesmanAddress::Informal);

    [[, $error]] = ($this->propose)(['address' => 'formal']);
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Budeme si vykat?')
        ->and($card['payload']['command']['type'])->toBe(SetTradesmanAddressCommand::NAME)
        ->and(($this->stored)())->toBe(TradesmanAddress::Informal);

    ($this->answer)('approve');
    [$invocation] = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', SetTradesmanAddress::class)->get()->all());
    [, $model] = ($this->propose)(['address' => 'formal']);

    expect([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and(($this->stored)())->toBe(TradesmanAddress::Formal)
        ->and($model->prompts()[0]->stablePrefix[2]->text)->toContain('Řemeslníkovi vykáš')->not->toContain('Řemeslníkovi tykáš');
});

it('odmítnutá karta oslovení nezmění', function () {
    ($this->propose)(['address' => 'formal']);

    ($this->answer)('decline');

    expect(($this->stored)())->toBe(TradesmanAddress::Informal)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('oslovení, které už je, a neplatná hodnota kartu nezaloží', function (array $input, string $said) {
    [[$text, $error]] = ($this->propose)($input);

    expect($error)->toBeTrue()->and($text)->toContain($said)->and(($this->cards)())->toBe([]);
})->with([
    'už tykání' => [['address' => 'informal'], 'není co měnit'],
    'neplatná hodnota' => [['address' => 'pane'], 'schématu'],
]);

/** Firma s vlastníkem (starší členství) a členem; `$owner` a `$member` jsou oslovení, která mají nastavená. */
function addressedScene(TradesmanAddress $owner, TradesmanAddress $member): Appointments
{
    $company = Companies::create('Hájek podlahy');
    $boss = Companies::user();
    Companies::addMember($company, $boss, 'owner');
    $worker = Companies::user();
    Companies::addMember($company, $worker, 'member');
    foreach ([[$boss, $owner], [$worker, $member]] as [$user, $address]) {
        $actor = Actor::tradesman($company->id, $user->id);
        app(Actions::class)->run($actor, new SetTradesmanAddress($address));
    }

    return Appointments::scene($company, workerId: $worker->id);
}

/** Vrstva 4 (firma a persona) prvního volání modelu v tahu řemeslníka scény. */
function addressedBrief(Appointments $scene): string
{
    return TradesmanTurns::ask($scene, 'Ahoj.', [Reply::withText('Ahoj.')])->prompts()[0]->stablePrefix[2]->text;
}

it('tah člena, který není vlastník, ho oslovuje podle jeho volby, ne podle vlastníka', function (TradesmanAddress $owner, TradesmanAddress $member, string $expected, string $other) {
    $brief = addressedBrief(addressedScene($owner, $member));

    expect($brief)->toContain($expected)->not->toContain($other);
})->with([
    'vlastník tyká, člen vyká' => [TradesmanAddress::Informal, TradesmanAddress::Formal, 'Řemeslníkovi vykáš', 'Řemeslníkovi tykáš'],
    'vlastník vyká, člen tyká' => [TradesmanAddress::Formal, TradesmanAddress::Informal, 'Řemeslníkovi tykáš', 'Řemeslníkovi vykáš'],
]);

it('tah zákazníka nese oslovení vlastníka, volba jiného člena ho nemění', function () {
    $scene = addressedScene(TradesmanAddress::Informal, TradesmanAddress::Formal);
    $room = (string) Rooms::sms($scene->company, '+420777123456', 'Můžete mi odvézt starý kotel?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, $room);

    expect($model->prompts()[0]->stablePrefix[2]->text)->toContain('Řemeslníkovi tykáš')->not->toContain('Řemeslníkovi vykáš');
});
