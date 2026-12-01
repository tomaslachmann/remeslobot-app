<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeTradeAndRegion\ProposeTradeAndRegionTool;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetTradeAndRegion\SetTradeAndRegionCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Obor a region firmy v rozhovoru (#307, UC-5): Bára je navrhne nástrojem `propose_trade_and_region` a zapíše je až
 * souhlas řemeslníka na kartě (`set_trade_and_region` → `SetTradeAndRegion`). Co Bára nepošle, zůstane, jak to firma má.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník řekne obor a region | karta s oběma údaji; po souhlasu jsou u firmy, před ním ne |
 * | řemeslník kartu odmítne | nic se nezapíše |
 * | údaje se mezitím změnily jinde | příkaz se neprovede, karta je neprovedená a Bára uslyší proč |
 * | firma obor má a řemeslník změní jen region | karta ukáže jen region, obor zůstane |
 * | druhý návrh nad stejnou verzí | starou kartu nahradí kartou s oběma změnami |
 * | čeká karta s jinou změnou a řemeslník vrátí údaj na stav firmy | čekající karta se stáhne, nová nevznikne, model dostane nechybovou odpověď |
 * | nic neposlal, nic se nemění, prázdný text, údaj moc dlouhý | karta nevznikne a model ví proč |
 * | smazání údaje (null) | karta ukáže „→ nic“, po souhlasu údaj zmizí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->propose = function (array $input) {
        $model = TradesmanTurns::ask($this->scene, 'Obor a region firmy.', [Reply::withToolCall(ProposeTradeAndRegionTool::NAME, $input, id: 'call_trade'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTradeAndRegionCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
    $this->answer = function (string $decision, int $card = 0): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[$card]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    $this->setOnCompany = fn (array $values) => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update([...$values, 'version' => DB::raw('version + 1')]);
});

afterEach(fn () => Turns::repairInserts());

it('obor a region řečené Báře: karta s oběma údaji, zapíše je až souhlas', function () {
    $version = ($this->company)()->version;

    $result = ($this->propose)(['trade' => 'podlahy', 'region' => 'Praha a okolí']);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Zapsat obor a region? Obor: nic → podlahy; Region: nic → Praha a okolí.')
        ->and($card['payload']['command'])->toEqual(['type' => SetTradeAndRegionCommand::NAME, 'input' => ['expected_version' => $version, 'trade' => 'podlahy', 'region' => 'Praha a okolí']])
        ->and([($this->company)()->trade, ($this->company)()->region])->toBe([null, null]);

    ($this->answer)('approve');
    [$invocation] = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', SetTradeAndRegion::class)->get()->all());

    expect([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and([($this->company)()->trade, ($this->company)()->region])->toBe(['podlahy', 'Praha a okolí'])
        ->and(($this->cards)()[0]['outcome'])->toBe('approved');
});

it('odmítnutá karta nic nezapíše', function () {
    ($this->propose)(['trade' => 'podlahy', 'region' => 'Praha']);

    ($this->answer)('decline');

    expect([($this->company)()->trade, ($this->company)()->region])->toBe([null, null])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('karta, kterou předběhla změna jinde, po souhlasu nic nepřepíše', function () {
    ($this->propose)(['trade' => 'podlahy']);
    ($this->setOnCompany)(['trade' => 'malování']);

    ($this->answer)('approve');
    $said = array_values(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'text_user'));

    expect(($this->company)()->trade)->toBe('malování')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(end($said)[1]['text'])->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('firma obor má a změní se jen region: karta ukáže region, obor zůstane', function () {
    ($this->setOnCompany)(['trade' => 'podlahy', 'region' => 'Praha']);

    ($this->propose)(['region' => 'Brno']);
    ($this->answer)('approve');

    expect(($this->cards)()[0]['payload']['text'])->toBe('Zapsat obor a region? Region: Praha → Brno.')
        ->and([($this->company)()->trade, ($this->company)()->region])->toBe(['podlahy', 'Brno']);
});

it('druhý návrh nad stejnou verzí starou kartu nahradí a nese obě změny', function () {
    ($this->propose)(['trade' => 'podlahy']);

    $result = ($this->propose)(['region' => 'Brno']);
    $cards = ($this->cards)();
    ($this->answer)('approve', 1);

    expect($result)->toBe([CardInResults::said($cards[1]['payload']['text'], ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_column($cards, 'status'))->toContain('withdrawn')
        ->and($cards[1]['payload']['text'])->toBe('Zapsat obor a region? Obor: nic → podlahy; Region: nic → Brno.')
        ->and([($this->company)()->trade, ($this->company)()->region])->toBe(['podlahy', 'Brno']);
});

it('čekající karta, kterou předběhla změna jinde, základem nové není', function () {
    ($this->propose)(['trade' => 'podlahy']);
    ($this->setOnCompany)(['region' => 'Plzeň']);

    ($this->propose)(['region' => 'Brno']);

    expect(($this->cards)()[1]['payload']['command']['input']['trade'])->toBeNull();
});

it('smazání údaje: karta ukáže „→ nic“ a po souhlasu údaj zmizí', function () {
    ($this->setOnCompany)(['trade' => 'podlahy', 'region' => 'Praha']);

    ($this->propose)(['region' => null]);
    ($this->answer)('approve');

    expect(($this->cards)()[0]['payload']['text'])->toBe('Zapsat obor a region? Region: Praha → nic.')
        ->and([($this->company)()->trade, ($this->company)()->region])->toBe(['podlahy', null]);
});

it('prázdný, nezměněný nebo moc dlouhý údaj kartu nezaloží a model ví proč', function (array $input, string $result) {
    ($this->setOnCompany)(['trade' => 'podlahy']);

    expect(($this->propose)($input))->toBe([$result, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'nic neposlal' => [[], 'Nic se nenavrhlo: Chybí obor nebo region, který se mění.'],
    'nic se nemění' => [['trade' => 'podlahy'], 'Nic se nenavrhlo: Obor a region jsou u firmy zapsané přesně takhle, není co měnit.'],
    'prázdný text místo null' => [['region' => '  '], 'Nic se nenavrhlo: Prázdný údaj nic nemaže: smazání je jen hodnota null. Když řemeslník údaj neřekl, nepošli ho.'],
    'moc dlouhý obor' => [['trade' => str_repeat('a', 256)], 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /trade: Maximum string length is 255, found 256'],
]);

it('údaj vrácený na stav firmy stáhne čekající kartu s jinou změnou a nová nevznikne', function () {
    ($this->setOnCompany)(['region' => 'Praha']);
    ($this->propose)(['region' => 'Brno']);

    $result = ($this->propose)(['region' => 'Praha']);
    $cards = ($this->cards)();

    expect($result[1])->toBeFalse()
        ->and($result[0])->toContain('Čekající kartu s jinou změnou jsem stáhla')
        ->and(array_column($cards, 'status'))->toBe(['withdrawn'])
        ->and(($this->company)()->region)->toBe('Praha');
});

it('stejný návrh podruhé druhou kartu nezaloží a výsledek nese text té čekající (#1696)', function () {
    ($this->propose)(['trade' => 'podlahy']);

    $again = ($this->propose)(['trade' => 'podlahy']);
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($again)->toBe([CardInResults::said($cards[0]['payload']['text']), false]);
});
