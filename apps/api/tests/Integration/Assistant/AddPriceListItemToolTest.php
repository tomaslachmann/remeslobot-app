<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Položka ceníku z věty řemeslníka (#1481) přes šev tahu s fake modelem: Bára zavolá `add_price_list_item` s názvem,
 * jednotkou a cenou, kód zapíše nepotvrzenou položku a založí kartu „Uložit do ceníku?“ s podpisem. Že model větu
 * přepíše správně a u jednotky mimo seznam se doptá, měří eval (TODO(#746)). Že nepotvrzená položka zákazníkovi cenu
 * nedá, drží `PriceClaimTest` (tvrzení `price` bere jen potvrzené, bez ohledu na původ).
 *
 * | Situace | Bára | Ceník |
 * |---|---|---|
 * | „Dej do ceníku kotvení lišt 40 za metr“ (plátce i neplátce, i s povolenou oblastí) | karta „Uložit do ceníku?“ s výchozí sazbou a podpisem | nepotvrzená položka `conversation`, sazba výchozí |
 * | první položka ceníku plátce (#526) | k výsledku věta, ať se zeptá, jestli ceny uvádí s DPH, nebo bez; u další položky, u neplátce ani vedle jediné vyřazené položky ne | – |
 * | základ cen s DPH | karta „… za 40 Kč/m včetně DPH 21 %?“ | – |
 * | „montáž 550 na hodinu“ (jiná jednotka z výčtu) | karta „… za 550 Kč/h …“ | nepotvrzená položka v hodinách |
 * | řemeslník kartu schválí s podpisem | – | položka potvrzená |
 * | jednotka mimo seznam | schéma volání odmítne (jednotka je výčet, popis říká doptat se) | nic, karta nevznikne |
 * | položka se stejným názvem a jednotkou je potvrzená | dostane, že v ceníku už je | beze změny, karta nevznikne |
 * | položka čeká s jinou cenou | dostane, že čeká s jinou cenou | beze změny, karta nevznikne |
 * | položka čeká se stejnou cenou (z diktátu, bez karty) | karta na ni | beze změny |
 * | řemeslník řekne sazbu („dej tam dvanáct“) | nová karta se sníženou sazbou nahradí čekající | jedna nepotvrzená položka |
 * | po řečené sazbě totéž volání bez sazby | čekající karta s řečenou sazbou zůstane, nová nevznikne | beze změny |
 * | totéž volání znovu (nová zpráva) | stejná čekající karta, nic nového | beze změny |
 * | zákaznický rozhovor | nástroj nemá (ToolCatalogTest) | nic |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    PriceList::vatPayer($this->scene->company, true);
    Turns::drainEvents();
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->add = function (array $input, string $said = 'Dej do ceníku kotvení lišt 40 za metr.'): array {
        $call = ['name' => 'Kotvení lišt', 'unit' => 'metre', 'unit_price' => 40, 'vat_code' => null, ...$input];
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(AddPriceListItemTool::NAME, $call, id: 'call_price'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ConfirmPriceListItemCommand::NAME])
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    // Věta pro model u první položky plátce (#526).
    $this->first = sprintf(AddPriceListItemTool::FIRST_ITEM, 'bez DPH');
    $this->items = fn (): array => array_map(fn (PriceListItem $item) => [$item->name, $item->unit->value, $item->unit_price, $item->vat_code, $item->state, $item->origin], PriceList::all($this->scene->company->id));
});

afterEach(fn () => Turns::repairInserts());

it('u první položky plátce dostane Bára, ať se zeptá na základ cen; u další položky už ne', function () {
    $first = ($this->add)([]);
    $second = ($this->add)(['name' => 'Montáž', 'unit' => 'hour', 'unit_price' => 550], 'Dej do ceníku montáž 550 na hodinu.');

    expect($first)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?', suffix: $this->first), false])
        ->and($second)->toBe([CardInResults::said('Uložit do ceníku „Montáž“ za 550 Kč/h bez DPH, DPH 21 %?'), false]);
});

it('vedle jediné vyřazené položky to první položka není: věta o základu nepřijde', function () {
    PriceList::acceptSignatures();
    $actor = $this->scene->tradesman();
    $old = CompanyActions::string(PriceList::add($this->scene->company, 'Stará lišta', 'metre', 3000, 'standard', actor: $actor)->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($this->scene->company, $old, actor: $actor);
    PriceList::retire($this->scene->company, $old, actor: $actor);

    expect(($this->add)([]))->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'), false])
        ->and(array_map(fn (PriceListItem $item) => $item->state, PriceList::all($this->scene->company->id)))->toBe([PriceListItemState::Retired, PriceListItemState::Unconfirmed]);
});

it('s cenami s DPH říká karta „včetně DPH“ a věta u první položky základ s DPH', function () {
    PriceList::run($this->scene->company, new RunStatement('update companies set price_basis = ? where id = ?', ['gross', $this->scene->company->id]));

    expect(($this->add)([]))->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m včetně DPH 21 %?', suffix: sprintf(AddPriceListItemTool::FIRST_ITEM, 's DPH')), false]);
});

it('položka z věty: nepotvrzená s výchozí sazbou a karta s podpisem, ani s povolenou oblastí nic nepotvrdí', function (bool $payer, bool $granted, string $text) {
    GrantedAreas::install($granted);
    PriceList::vatPayer($this->scene->company, $payer);
    $vat = $payer ? 'standard' : null;

    $result = ($this->add)([]);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($text, suffix: $payer ? sprintf(AddPriceListItemTool::FIRST_ITEM, 'bez DPH') : ''), false])
        ->and($card['payload']['text'])->toBe($text)
        ->and($card['payload']['command']['input'])->toMatchArray(['expected_version' => 1, 'vat_code' => $vat])
        ->and($card['signed'])->toBeTrue()
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4000, $vat, PriceListItemState::Unconfirmed, PriceListItemOrigin::Conversation]]);
})->with([
    'plátce' => [true, false, 'Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'],
    'plátce s povolenou oblastí' => [true, true, 'Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'],
    'neplátce' => [false, false, 'Uložit do ceníku „Kotvení lišt“ za 40 Kč/m, bez DPH?'],
]);

it('jiná jednotka z výčtu: položka i karta mají jednotku z volání', function () {
    $result = ($this->add)(['name' => 'Montáž', 'unit' => 'hour', 'unit_price' => 550], 'Dej do ceníku montáž 550 na hodinu.');

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Montáž“ za 550 Kč/h bez DPH, DPH 21 %?', suffix: $this->first), false])
        ->and(($this->items)())->toBe([['Montáž', 'hour', 55000, 'standard', PriceListItemState::Unconfirmed, PriceListItemOrigin::Conversation]]);
});

it('cena s haléři jako číslo, jak zní: položka nese haléře přesně', function () {
    $result = ($this->add)(['unit_price' => 40.5], 'Dej do ceníku kotvení lišt 40,50 za metr.');

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40,50 Kč/m bez DPH, DPH 21 %?', suffix: $this->first), false])
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4050, 'standard', PriceListItemState::Unconfirmed, PriceListItemOrigin::Conversation]]);
});

it('cena, která není částka v korunách, se nezapíše a Bára dostane proč', function () {
    expect(($this->add)(['unit_price' => 40.505]))->toBe([AddPriceListItemTool::NOT_ADDED.MoneyInput::INVALID, true])
        ->and(($this->items)())->toBe([])
        ->and(($this->cards)())->toBe([]);
});

it('po souhlasu s podpisem zařízení je položka potvrzená', function () {
    ($this->add)([]);
    [$card] = ($this->cards)();
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));

    Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], new DeviceSignature($card['hash'], $signature));
    Turns::drainEvents();

    expect(($this->items)()[0][4])->toBe(PriceListItemState::Confirmed)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Approved->value);
});

it('jednotka mimo seznam: nic se nezapíše a Bára dostane, že jednotka není ve výčtu', function () {
    $result = ($this->add)(['unit' => 'pytel']);

    expect($result)->toBe(['Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /unit: The data should match one item from enum', true])
        ->and(($this->items)())->toBe([])
        ->and(($this->cards)())->toBe([]);
});

it('položka se stejným názvem a jednotkou už v ceníku je: potvrzená nebo čekající s jinou cenou zůstane a karta nevznikne', function (bool $confirmed, string $said) {
    $actor = $this->scene->tradesman();
    $id = CompanyActions::string(PriceList::add($this->scene->company, 'Kotvení lišt', 'metre', 5000, 'standard', actor: $actor)->data['item_id'] ?? null, 'Položka nevznikla.');
    if ($confirmed) {
        PriceList::acceptSignatures();
        PriceList::confirm($this->scene->company, $id, actor: $actor);
    }
    $before = ($this->items)();

    $result = ($this->add)([]);

    expect($result)->toBe([AddPriceListItemTool::NOT_ADDED.sprintf($said, '50 Kč/m'), true])
        ->and(($this->items)())->toBe($before)
        ->and(($this->cards)())->toBe([]);
})->with([
    'potvrzená' => [true, AddPriceListItemTool::CONFIRMED],
    'čeká s jinou cenou' => [false, AddPriceListItemTool::WAITING_OTHER_PRICE],
]);

it('položka čeká se stejnou cenou bez karty (z diktátu): karta vznikne na ni', function () {
    PriceList::add($this->scene->company, 'Kotvení lišt', 'metre', 4000, 'standard', actor: $this->scene->tradesman());
    $before = ($this->items)();

    ($this->add)([]);

    expect(($this->items)())->toBe($before)
        ->and(array_column(array_column(($this->cards)(), 'payload'), 'text'))->toBe(['Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?']);
});

it('řečená sazba: nová karta se sníženou sazbou nahradí čekající, položka je jedna', function () {
    ($this->add)([]);

    $result = ($this->add)(['vat_code' => 'reduced'], 'Dej tam dvanáct.');
    $cards = ($this->cards)();

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 12 %?', ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['vat_code'], $card['outcome']], $cards))
        ->toBe([['standard', SettlementOutcome::Withdrawn->value], ['reduced', null]])
        ->and(($this->items)())->toHaveCount(1);
});

it('řečená sazba vydrží: další volání bez sazby nechá čekající kartu s 12 % a novou nezaloží', function () {
    ($this->add)([]);
    ($this->add)(['vat_code' => 'reduced'], 'Dej tam dvanáct.');
    $before = ($this->cards)();

    $result = ($this->add)([], 'Kotvení lišt je za 40 za metr, jak jsem říkal.');

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 12 %?'), false])
        ->and(($this->cards)())->toBe($before)
        ->and(($this->items)())->toHaveCount(1);
});

it('totéž volání znovu nic nového nezaloží: stejná čekající karta, jedna položka', function () {
    ($this->add)([]);
    $before = [($this->items)(), ($this->cards)()];

    $result = ($this->add)([]);

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'), false])
        ->and([($this->items)(), ($this->cards)()])->toBe($before);
});
