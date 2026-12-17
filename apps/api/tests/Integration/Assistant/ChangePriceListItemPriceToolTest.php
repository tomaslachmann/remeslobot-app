<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Změna ceny položky ceníku z věty řemeslníka (#1551) přes šev tahu s fake modelem: Bára zavolá
 * `change_price_list_item_price` s položkou a novou cenou, kód založí kartu „Změnit v ceníku…?“ s podpisem existujícím
 * příkazem. Kterou z podobných položek řemeslník myslí a že se u dvou doptá, měří eval (TODO(#746)); kód odmítne jen
 * položku, kterou ve firmě nenajde.
 *
 * | Situace | Bára | Ceník |
 * |---|---|---|
 * | „Vinyl už beru za 380“, potvrzená položka v m² (ID i adresa `price_list/…`, i s povolenou oblastí) | karta „Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?“ s podpisem | dokud karta čeká, 350 Kč |
 * | řemeslník kartu schválí s podpisem | – | 380 Kč, původ `conversation`, jednotka, sazba i stav beze změny |
 * | položka v hodinách (jiná jednotka než m²) | karta „… za h?“ | beze změny |
 * | položka neznámá, jiné firmy, nebo adresa jiného druhu | dostane, že položku nemá a ať ji najde a u víc se zeptá | nic, karta nevznikne |
 * | položka nepotvrzená | dostane, že není potvrzená | nic, karta nevznikne |
 * | položka vyřazená (#525) | dostane, že je z ceníku vyřazená | nic, karta nevznikne |
 * | stejná cena jako v ceníku | dostane, že to tak už je | nic, karta nevznikne |
 * | čekající karta téže položky (350 → 380), pak „nech to za 350“ | čekající kartu stáhne a dostane, že cena zůstává | 350 Kč, žádná karta nečeká |
 * | cena mimo meze | dostane, že cena do ceníku nejde | nic, karta nevznikne |
 * | čekající karta téže položky, jiná cena | nová karta nahradí čekající | beze změny |
 * | čeká karta položky A, pak změna ceny položky B | karta A dál čeká, vznikne karta B | beze změny |
 * | totéž volání znovu (nová zpráva) | stejná čekající karta, nic nového | beze změny |
 * | zákaznický rozhovor | nástroj nemá (ToolCatalogTest) | nic |
 * | večerní porada Hlídače, opakovaná řečená cena na fakturách (#1224) | karta stejným nástrojem, viz BriefingSaidPriceOfferTest | beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    PriceList::vatPayer($this->scene->company, true);
    // Skutečný klíč zařízení řemeslníka: podepíše potvrzení položky v přípravě i souhlas s kartou.
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
    // Potvrzená položka ceníku (verze 2); vrátí její ID.
    $this->confirmed = function (string $name, string $unit, int $price): string {
        $actor = $this->scene->tradesman();
        $id = CompanyActions::string(PriceList::add($this->scene->company, $name, $unit, $price, 'standard', actor: $actor)->data['item_id'] ?? null, 'Položka nevznikla.');
        $confirm = ConfirmPriceListItem::direct($id, 1);
        PriceList::run($this->scene->company, $confirm, $this->key->sign($confirm->signedMessage($actor)), $actor);

        return $id;
    };
    $this->vinyl = ($this->confirmed)('Pokládka vinylu', 'square_metre', 35000);
    Turns::drainEvents();
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->change = function (array $input, string $said = 'Vinyl už beru za 380.'): array {
        $call = ['price_list_item_id' => $this->vinyl, 'unit_price' => 380, ...$input];
        $id = RecordAddress::idOf($call['price_list_item_id']);
        if ($id !== null) {
            BlindFake::knows($id, 'položka ceníku z přípravy testu (i neznámá nebo cizí schválně); Bára ji v rozhovoru najde přes search_records, test ten krok vynechává');
        }
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(ChangePriceListItemPriceTool::NAME, $call, id: 'call_price'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ChangePriceListItemPriceCommand::NAME])
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->items = fn (): array => array_map(fn (PriceListItem $item) => [$item->name, $item->unit->value, $item->unit_price, $item->vat_code, $item->state, $item->origin], PriceList::all($this->scene->company->id));
});

afterEach(fn () => Turns::repairInserts());

it('cena z věty: karta s podpisem i s povolenou oblastí, do souhlasu platí stará cena', function (bool $granted, bool $address) {
    GrantedAreas::install($granted);
    $before = ($this->items)();

    $result = ($this->change)($address ? ['price_list_item_id' => 'price_list/'.$this->vinyl] : []);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?'), false])
        ->and($card['payload']['command']['input'])->toMatchArray(['item_id' => $this->vinyl, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'conversation'])
        ->and($card['signed'])->toBeTrue()
        ->and(($this->items)())->toBe($before);
})->with([
    'ID položky' => [false, false],
    'adresa z hledání' => [false, true],
    'povolená oblast' => [true, false],
]);

it('po souhlasu s podpisem platí nová cena s původem z rozhovoru; jednotka, sazba a stav zůstanou', function () {
    ($this->change)([]);
    [$card] = ($this->cards)();

    $signature = $this->key->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));

    Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], new DeviceSignature($card['hash'], $signature));
    Turns::drainEvents();

    expect(($this->items)())->toBe([['Pokládka vinylu', 'square_metre', 38000, 'standard', PriceListItemState::Confirmed, PriceListItemOrigin::Conversation]])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Approved->value);
});

it('jiná jednotka než m²: karta nese jednotku položky', function () {
    $id = ($this->confirmed)('Montáž', 'hour', 55000);

    $result = ($this->change)(['price_list_item_id' => $id, 'unit_price' => 600], 'Montáž už je za 600 na hodinu.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Montáž“ z 550 Kč na 600 Kč za h?'), false]);
});

it('položku, kterou ve firmě nenajde, nezmění: Bára dostane, ať ji najde a u víc se zeptá', function (Closure $given) {
    $before = ($this->items)();

    $result = ($this->change)(['price_list_item_id' => $given($this->vinyl)]);

    expect($result)->toBe([ChangePriceListItemPriceTool::NOT_CHANGED.ChangePriceListItemPriceTool::NOT_FOUND, true])
        ->and(($this->items)())->toBe($before)
        ->and(($this->cards)())->toBe([]);
})->with([
    'neznámé ID' => [fn () => (string) Str::uuid7()],
    'položka jiné firmy' => [fn () => PriceList::item(Companies::create('Cizí podlahy'))],
    'adresa jiného druhu' => [fn (string $vinyl) => 'jobs/'.$vinyl],
    'název místo ID' => [fn () => 'Pokládka vinylu'],
]);

it('nepotvrzenou položku nezmění a Bára dostane proč', function () {
    $id = CompanyActions::string(PriceList::add($this->scene->company, 'Lišty', 'metre', 4000, 'standard', actor: $this->scene->tradesman())->data['item_id'] ?? null, 'Položka nevznikla.');

    $result = ($this->change)(['price_list_item_id' => $id, 'unit_price' => 50]);

    expect($result)->toBe([ChangePriceListItemPriceTool::NOT_CHANGED.sprintf(ChangePriceListItemPriceTool::UNCONFIRMED, 'Lišty', '40 Kč/m'), true])
        ->and(($this->cards)())->toBe([]);
});

it('vyřazenou položku nezmění a Bára dostane, že je vyřazená, ne že čeká na potvrzení', function () {
    $actor = $this->scene->tradesman();
    $retire = RetirePriceListItem::direct($this->vinyl, 2);
    PriceList::run($this->scene->company, $retire, $this->key->sign($retire->signedMessage($actor)), $actor);
    Turns::drainEvents();

    expect(($this->change)([]))->toBe([ChangePriceListItemPriceTool::NOT_CHANGED.'Položka je z ceníku vyřazená.', true])
        ->and(($this->cards)())->toBe([]);
});

it('stejná cena nebo cena mimo meze: karta nevznikne a Bára dostane proč', function (int|float $price, string $said) {
    $before = ($this->items)();

    $result = ($this->change)(['unit_price' => $price]);

    expect($result)->toBe([ChangePriceListItemPriceTool::NOT_CHANGED.$said, true])
        ->and(($this->items)())->toBe($before)
        ->and(($this->cards)())->toBe([]);
})->with([
    'stejná cena' => [350, sprintf(ChangePriceListItemPriceTool::SAME_PRICE, 'Pokládka vinylu', '350 Kč/m²')],
    'záporná cena' => [-1, MoneyInput::INVALID],
    'víc než dvě desetinná místa' => [380.555, MoneyInput::INVALID],
]);

it('cena s haléři jako číslo, jak zní: karta nese haléře přesně', function (int|float $said, int $hellers, string $text) {
    $result = ($this->change)(['unit_price' => $said], 'Vinyl už beru za 380,50.');
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($text), false])
        ->and($card['payload']['command']['input']['unit_price'])->toBe($hellers);
})->with([
    'desetinné číslo' => [380.5, 38050, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380,50 Kč za m²?'],
    'desetinné číslo s nepřesným zápisem v počítači' => [0.29, 29, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 0,29 Kč za m²?'],
    'celé číslo s nulami' => [380.0, 38000, 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?'],
]);

it('jiná cena téže položky: nová karta nahradí čekající', function () {
    ($this->change)([]);

    $result = ($this->change)(['unit_price' => 390], 'Ne, za 390.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 390 Kč za m²?', ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['unit_price'], $card['outcome']], ($this->cards)()))
        ->toBe([[38000, SettlementOutcome::Withdrawn->value], [39000, null]])
        ->and(($this->items)()[0][2])->toBe(35000);
});

it('totéž volání znovu nic nového nezaloží: stejná čekající karta', function () {
    ($this->change)([]);
    $before = [($this->items)(), ($this->cards)()];

    $result = ($this->change)([], 'Vinyl je za 380, jak jsem říkal.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?'), false])
        ->and([($this->items)(), ($this->cards)()])->toBe($before);
});

it('stejná cena, když čeká karta téže položky s jinou cenou: kartu stáhne, ať nejde omylem podepsat', function () {
    ($this->change)([]);

    $result = ($this->change)(['unit_price' => 350], 'Ne, nech to za 350.');

    expect($result)->toBe([sprintf(ChangePriceListItemPriceTool::WITHDRAWN, 'Pokládka vinylu', '350 Kč/m²'), false])
        ->and(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value])
        ->and(($this->items)()[0][2])->toBe(35000);
});

it('změna jiné položky čekající kartu nenahradí: karta vinylu čeká dál a vznikne karta montáže', function () {
    $assembly = ($this->confirmed)('Montáž', 'hour', 55000);
    ($this->change)([]);
    [$vinyl] = ($this->cards)();

    ($this->change)(['price_list_item_id' => $assembly, 'unit_price' => 600], 'Montáž už je za 600 na hodinu.');
    $cards = ($this->cards)();

    expect(array_map(fn (array $card) => [$card['payload']['command']['input']['item_id'], $card['outcome']], $cards))
        ->toBe([[$this->vinyl, null], [$assembly, null]])
        ->and($cards[0])->toBe($vinyl);
});
