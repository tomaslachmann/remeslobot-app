<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\EditPriceListItem\EditPriceListItemTool;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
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
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Úprava položky ceníku z věty řemeslníka (#525, story #524 UC-5) přes šev tahu s fake modelem: Bára zavolá
 * `edit_price_list_item` s položkou a tím, co se mění. Nepotvrzenou položku kód opraví hned a dá novou kartu „Uložit do
 * ceníku?“; potvrzenou navrhne kartou „Změnit v ceníku?“ s podpisem. Kterou položku řemeslník myslí, měří eval
 * (TODO(#746)).
 *
 * | Situace | Bára | Ceník |
 * |---|---|---|
 * | nepotvrzená „Kotvení lišt“ za metr, „je to za kus“ | nová karta „Uložit do ceníku „Kotvení lišt“ za 40 Kč/ks …?“; čekající karta téže položky se nahradí | položka opravená, dál nepotvrzená |
 * | nepotvrzená, jiná cena nebo sazba | oprava sama, nová karta | položka opravená |
 * | nepotvrzená, nic se nemění | karta na položku, jak je | beze změny |
 * | potvrzená, změna sazby | karta „Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m² bez DPH, DPH 12 %?“ s podpisem; po souhlasu nová sazba | do souhlasu beze změny |
 * | potvrzená, nový název | karta „… na „Vinyl“ za …?“ | do souhlasu beze změny |
 * | potvrzená, jiná jednotka s cenou / bez ceny | karta s cenou v nové jednotce / dostane, že potřebuje cenu | beze změny |
 * | potvrzená, jen jiná cena | dostane, ať cenu mění change_price_list_item_price | beze změny |
 * | potvrzená, nic se nemění | dostane, že to tak už je | beze změny |
 * | potvrzená, název a jednotka jiné nevyřazené položky | dostane, že ji už v ceníku má | beze změny |
 * | plátce, potvrzená položka bez sazby (po změně plátcovství), bez řečené sazby | karta s výchozí sazbou | do souhlasu beze změny |
 * | vyřazená nebo neznámá položka | dostane proč | nic |
 * | zákaznický rozhovor | nástroj nemá (ToolCatalogTest) | nic |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    PriceList::vatPayer($this->scene->company, true);
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
    $this->actor = $this->scene->tradesman();
    // Nepotvrzená položka; vrátí její ID.
    $this->unconfirmed = fn (string $name = 'Kotvení lišt', string $unit = 'metre', int $price = 4000, ?string $vat = 'standard'): string => CompanyActions::string(PriceList::add($this->scene->company, $name, $unit, $price, $vat, actor: $this->actor)->data['item_id'] ?? null, 'Položka nevznikla.');
    // Potvrzená položka (verze 2); vrátí její ID.
    $this->confirmed = function (string $name = 'Pokládka vinylu', string $unit = 'square_metre', int $price = 35000, ?string $vat = 'standard'): string {
        $id = ($this->unconfirmed)($name, $unit, $price, $vat);
        $confirm = ConfirmPriceListItem::direct($id, 1);
        PriceList::run($this->scene->company, $confirm, $this->key->sign($confirm->signedMessage($this->actor)), $this->actor);

        return $id;
    };
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->edit = function (string $id, array $input, string $said = 'Oprav to.'): array {
        $call = ['price_list_item_id' => $id, 'name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, ...$input];
        $known = RecordAddress::idOf($id);
        if ($known !== null) {
            BlindFake::knows($known, 'položka ceníku z přípravy testu; Bára ji v rozhovoru najde přes search_records, test ten krok vynechává');
        }
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(EditPriceListItemTool::NAME, $call, id: 'call_edit'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (string $command): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$command])
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->items = fn (): array => array_map(fn (PriceListItem $item) => [$item->name, $item->unit->value, $item->unit_price, $item->vat_code, $item->state], PriceList::all($this->scene->company->id));
    $this->approve = function (array $card): void {
        $signature = $this->key->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], new DeviceSignature($card['hash'], $signature));
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('nepotvrzenou položku opraví sama a dá novou kartu „Uložit do ceníku?“, která nahradí čekající kartu téže položky', function () {
    $id = ($this->unconfirmed)();
    $first = ($this->edit)($id, ['unit_price' => 45], 'Kotvení je za 45.');

    $result = ($this->edit)($id, ['unit' => 'piece'], 'Kotvení lišt je za kus.');
    $cards = ($this->cards)(ConfirmPriceListItemCommand::NAME);

    expect($first)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 45 Kč/m bez DPH, DPH 21 %?'), false])
        ->and($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 45 Kč/ks bez DPH, DPH 21 %?', ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input'], $card['outcome'], $card['signed']], $cards))->toBe([
            [['item_id' => $id, 'vat_code' => 'standard', 'expected_version' => 2], SettlementOutcome::Withdrawn->value, true],
            [['item_id' => $id, 'vat_code' => 'standard', 'expected_version' => 3], null, true],
        ])
        ->and(($this->items)())->toBe([['Kotvení lišt', 'piece', 4500, 'standard', PriceListItemState::Unconfirmed]]);
});

it('nepotvrzená položka: řečená sazba se opraví hned a po souhlasu s kartou je položka potvrzená', function () {
    $id = ($this->unconfirmed)();

    $result = ($this->edit)($id, ['vat_code' => 'reduced'], 'U kotvení je dvanáct procent.');
    [$card] = ($this->cards)(ConfirmPriceListItemCommand::NAME);
    ($this->approve)($card);

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 12 %?'), false])
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4000, 'reduced', PriceListItemState::Confirmed]]);
});

it('nepotvrzená položka beze změny: karta na položku, jak je', function () {
    $id = ($this->unconfirmed)();

    $result = ($this->edit)($id, ['unit_price' => 40]);

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'), false])
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME)[0]['payload']['command']['input']['expected_version'])->toBe(1)
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4000, 'standard', PriceListItemState::Unconfirmed]]);
});

it('potvrzená položka: změna sazby nebo názvu jde kartou s podpisem a platí až po souhlasu', function (array $input, string $text, array $after) {
    $id = ($this->confirmed)();
    $before = ($this->items)();

    $result = ($this->edit)($id, $input);
    [$card] = ($this->cards)(EditConfirmedPriceListItemCommand::NAME);
    $waiting = ($this->items)();
    ($this->approve)($card);

    expect($result)->toBe([CardInResults::said($text), false])
        ->and($card['signed'])->toBeTrue()
        ->and($waiting)->toBe($before)
        ->and(($this->items)())->toBe([$after])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME)[0]['outcome'])->toBe(SettlementOutcome::Approved->value);
})->with([
    'sazba' => [['vat_code' => 'reduced'], 'Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m² bez DPH, DPH 12 %?', ['Pokládka vinylu', 'square_metre', 35000, 'reduced', PriceListItemState::Confirmed]],
    'název' => [['name' => 'Vinyl'], 'Změnit v ceníku „Pokládka vinylu“ na „Vinyl“ za 350 Kč/m² bez DPH, DPH 21 %?', ['Vinyl', 'square_metre', 35000, 'standard', PriceListItemState::Confirmed]],
    'jednotka s cenou' => [['unit' => 'metre', 'unit_price' => 120], 'Změnit v ceníku „Pokládka vinylu“ na 120 Kč/m bez DPH, DPH 21 %?', ['Pokládka vinylu', 'metre', 12000, 'standard', PriceListItemState::Confirmed]],
]);

it('potvrzená položka: co úpravou nejde, karta nevznikne a Bára dostane proč', function (array $input, string $said) {
    $id = ($this->confirmed)();
    ($this->confirmed)('Vinyl');
    $before = ($this->items)();

    $result = ($this->edit)($id, $input);

    expect($result)->toBe([EditPriceListItemTool::NOT_EDITED.$said, true])
        ->and(($this->items)())->toBe($before)
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME))->toBe([]);
})->with([
    'jen jiná cena' => [['unit_price' => 380], EditPriceListItemTool::CONFIRMED_PRICE],
    'jednotka bez ceny' => [['unit' => 'metre'], 'Se změnou jednotky potřebuju i cenu v nové jednotce.'],
    'nic se nemění' => [['vat_code' => 'standard', 'unit_price' => 350], sprintf(EditPriceListItemTool::UNCHANGED, 'Pokládka vinylu', '350 Kč/m²')],
    'název jiné položky' => [['name' => 'Vinyl'], 'Tuhle položku se stejnou jednotkou už v ceníku máš.'],
]);

it('plátce s potvrzenou položkou bez sazby (po změně plátcovství): karta opraví sazbu na výchozí i bez řečené sazby', function () {
    PriceList::vatPayer($this->scene->company, false);
    $id = ($this->confirmed)(vat: null);
    PriceList::vatPayer($this->scene->company, true);

    $result = ($this->edit)($id, [], 'Oprav u vinylu DPH.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m² bez DPH, DPH 21 %?'), false])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME)[0]['payload']['command']['input'])
        ->toMatchArray(['vat_code' => 'standard', 'unit_price' => null, 'expected_version' => 2]);
});

it('vyřazenou, neznámou položku nebo cenu, která není částka, nezmění a Bára dostane proč', function (Closure $given, mixed $price, string $said) {
    $id = ($this->confirmed)();
    $retire = RetirePriceListItem::direct($id, 2);
    PriceList::run($this->scene->company, $retire, $this->key->sign($retire->signedMessage($this->actor)), $this->actor);
    Turns::drainEvents();
    $before = ($this->items)();

    $result = ($this->edit)($given($id), ['unit_price' => $price, 'unit' => 'metre']);

    expect($result)->toBe([EditPriceListItemTool::NOT_EDITED.$said, true])
        ->and(($this->items)())->toBe($before);
})->with([
    'vyřazená' => [fn (string $id) => $id, 120, 'Položka je z ceníku vyřazená.'],
    'neznámá' => [fn () => (string) Str::uuid7(), 120, ChangePriceListItemPriceTool::NOT_FOUND],
    'cena mimo částku' => [fn (string $id) => $id, 1.505, MoneyInput::INVALID],
]);
