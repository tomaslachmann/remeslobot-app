<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\RetirePriceListItem\RetirePriceListItemTool;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\RetirePriceListItem\RetirePriceListItemCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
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
 * Vyřazení položky ceníku z věty řemeslníka (#525, story #524 UC-5) přes šev tahu s fake modelem: Bára zavolá
 * `retire_price_list_item`, kód založí kartu „Vyřadit z ceníku?“ s podpisem. Co vyřazená položka znamená pro kontext,
 * zákazníka, unikát a doklady, drží `RetireAndCorrectPriceListItemTest`.
 *
 * | Situace | Bára | Ceník |
 * |---|---|---|
 * | „Lepení koberců už nedělám, vyhoď to“ (ID i adresa, i s povolenou oblastí) | karta „Vyřadit z ceníku „Lepení koberců“ za 120 Kč/m²?“ s podpisem | do souhlasu potvrzená |
 * | souhlas s podpisem | – | vyřazená |
 * | zamítnutí karty | – | zůstane potvrzená |
 * | po vyřazení stejný název a jednotka | `add_price_list_item` zapíše novou položku | vyřazená + nová nepotvrzená |
 * | nepotvrzená položka | karta stejně (jedna akce s podpisem) | do souhlasu beze změny |
 * | vyřazená, neznámá nebo cizí položka | dostane proč | nic, karta nevznikne |
 * | totéž volání znovu | stejná čekající karta | beze změny |
 * | zákaznický rozhovor | nástroj nemá (ToolCatalogTest) | nic |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    PriceList::vatPayer($this->scene->company, true);
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
    $actor = $this->scene->tradesman();
    $this->carpet = CompanyActions::string(PriceList::add($this->scene->company, 'Lepení koberců', 'square_metre', 12000, 'standard', actor: $actor)->data['item_id'] ?? null, 'Položka nevznikla.');
    $confirm = ConfirmPriceListItem::direct($this->carpet, 1);
    PriceList::run($this->scene->company, $confirm, $this->key->sign($confirm->signedMessage($actor)), $actor);
    Turns::drainEvents();
    $this->ask = function (string $tool, array $call, string $said): array {
        $known = RecordAddress::idOf((string) ($call['price_list_item_id'] ?? ''));
        if ($known !== null) {
            BlindFake::knows($known, 'položka ceníku z přípravy testu (i neznámá nebo cizí schválně); Bára ji v rozhovoru najde přes search_records, test ten krok vynechává');
        }
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall($tool, $call, id: 'call_retire'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->retire = fn (?string $id = null): array => ($this->ask)(RetirePriceListItemTool::NAME, ['price_list_item_id' => $id ?? $this->carpet], 'Lepení koberců už nedělám, vyhoď to.');
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RetirePriceListItemCommand::NAME])
        ->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->items = fn (): array => array_map(fn (PriceListItem $item) => [$item->name, $item->state], PriceList::all($this->scene->company->id));
    $this->answer = function (array $card, string $decision): void {
        $signature = $this->key->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => $decision]));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => $decision], $decision === 'approve' ? new DeviceSignature($card['hash'], $signature) : null);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('vyřazení z věty: karta s podpisem i s povolenou oblastí, do souhlasu položka platí', function (bool $granted, bool $address) {
    GrantedAreas::install($granted);

    $result = ($this->retire)($address ? 'price_list/'.$this->carpet : null);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said('Vyřadit z ceníku „Lepení koberců“ za 120 Kč/m²?'), false])
        ->and($card['payload']['command']['input'])->toBe(['item_id' => $this->carpet, 'expected_version' => 2])
        ->and($card['signed'])->toBeTrue()
        ->and(($this->items)())->toBe([['Lepení koberců', PriceListItemState::Confirmed]]);
})->with([
    'ID položky' => [false, false],
    'adresa z hledání' => [false, true],
    'povolená oblast' => [true, false],
]);

it('po souhlasu s podpisem je položka vyřazená, po zamítnutí zůstane potvrzená', function (string $decision, PriceListItemState $state, SettlementOutcome $outcome) {
    ($this->retire)();
    [$card] = ($this->cards)();

    ($this->answer)($card, $decision);

    expect(($this->items)())->toBe([['Lepení koberců', $state]])
        ->and(($this->cards)()[0]['outcome'])->toBe($outcome->value);
})->with([
    'souhlas' => ['approve', PriceListItemState::Retired, SettlementOutcome::Approved],
    'zamítnutí' => ['decline', PriceListItemState::Confirmed, SettlementOutcome::Declined],
]);

it('po vyřazení jde stejný název a jednotku přidat znovu', function () {
    ($this->retire)();
    ($this->answer)(($this->cards)()[0], 'approve');

    $result = ($this->ask)(AddPriceListItemTool::NAME, ['name' => 'Lepení koberců', 'unit' => 'square_metre', 'unit_price' => 130, 'vat_code' => null], 'Lepení koberců zase dělám, za 130.');

    expect($result[1])->toBeFalse()
        ->and(($this->items)())->toBe([['Lepení koberců', PriceListItemState::Retired], ['Lepení koberců', PriceListItemState::Unconfirmed]]);
});

it('nepotvrzenou položku vyřadí stejnou kartou s podpisem', function () {
    $id = CompanyActions::string(PriceList::add($this->scene->company, 'Lišty', 'metre', 4000, 'standard', actor: $this->scene->tradesman())->data['item_id'] ?? null, 'Položka nevznikla.');

    $result = ($this->retire)($id);

    expect($result)->toBe([CardInResults::said('Vyřadit z ceníku „Lišty“ za 40 Kč/m?'), false])
        ->and(($this->cards)()[0]['signed'])->toBeTrue();
});

it('vyřazenou, neznámou nebo cizí položku nevyřadí a Bára dostane proč', function (Closure $given, string $said) {
    ($this->retire)();
    ($this->answer)(($this->cards)()[0], 'approve');

    $result = ($this->retire)($given($this->carpet));

    expect($result)->toBe([RetirePriceListItemTool::NOT_RETIRED.$said, true])
        ->and(($this->cards)())->toHaveCount(1);
})->with([
    'vyřazená' => [fn (string $carpet) => $carpet, 'Položka je z ceníku vyřazená.'],
    'neznámá' => [fn () => (string) Str::uuid7(), ChangePriceListItemPriceTool::NOT_FOUND],
    'cizí firmy' => [fn () => PriceList::item(Companies::create('Cizí podlahy')), ChangePriceListItemPriceTool::NOT_FOUND],
]);

it('totéž volání znovu nic nového nezaloží: stejná čekající karta', function () {
    ($this->retire)();
    $before = ($this->cards)();

    $result = ($this->retire)();

    expect($result)->toBe([CardInResults::said('Vyřadit z ceníku „Lepení koberců“ za 120 Kč/m²?'), false])
        ->and(($this->cards)())->toBe($before);
});
