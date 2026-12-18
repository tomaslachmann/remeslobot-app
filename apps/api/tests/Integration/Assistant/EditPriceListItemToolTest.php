<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\EditPriceListItem\EditPriceListItemTool;
use App\Domain\Assistant\Tools\EditPriceListItem\PriceBasisCard;
use App\Domain\Company\Actions\SetPriceBasis;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
use App\Domain\Proposals\Commands\SetPriceBasis\SetPriceBasisCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Withdrawals\PriceBasis\PriceBasisWithdrawal;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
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
 * | potvrzená, jen jiná cena (i s povolenou oblastí) | karta „Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?“ s podpisem příkazem změny ceny (týž jako Hlídač, review #2108 S2); po souhlasu nová cena | do souhlasu beze změny |
 * | potvrzená, jiná cena téže položky, když čeká karta s cenou | nová karta nahradí čekající | beze změny |
 * | potvrzená, jiná cena a k tomu název | dostane, ať pošle napřed jen cenu | beze změny |
 * | potvrzená, nic se nemění | dostane, že to tak už je | beze změny |
 * | čeká karta úpravy nebo ceny téže položky, pak „ne, nech to, jak to je“ | čekající kartu stáhne a dostane, že položka zůstává (review #2108 S1) | beze změny |
 * | čeká karta přejmenování i karta ceny, pak „cenu nech“ / „název nech“ / „nech to celé“ | stáhne jen kartu ceny / jen kartu názvu / obě (review #2108 S5) | beze změny |
 * | potvrzená položka s nesedící sazbou (po změně plátcovství), jen jiná cena | karta změny ceny se sazbou, jak je, a Bára dostane, ať sazbu nabídne opravit po schválení ceny (review #2108 S4) | do souhlasu beze změny |
 * | změna sazby (řečená nebo kvůli plátcovství) | výsledek pro model řekne, že se mění i sazba (review #2108 L4) | – |
 * | potvrzená, název a jednotka jiné nevyřazené položky | dostane, že ji už v ceníku má | beze změny |
 * | plátce, potvrzená položka bez sazby (po změně plátcovství), bez řečené sazby | karta s výchozí sazbou | do souhlasu beze změny |
 * | vyřazená, neznámá nebo cizí položka (i nepotvrzená cizí) | dostane proč | nic, cizí položka beze změny |
 * | plátce: „ceny mám s DPH“ (#526) | karta „Brát ceny v ceníku jako ceny s DPH? …“ s Face ID a věta, ať řekne, že čísla zůstanou; po souhlasu základ s DPH a čekající „Uložit do ceníku …“ se starým „bez DPH“ se stáhne | čísla beze změny |
 * | souhlas se základem, čekají „Uložit do ceníku“, „Změnit v ceníku“ (název), změna ceny a karta jiné firmy (review #2113 S1, L3) | první dvě stažené s důvodem `price_basis_changed` (položka, „s DPH“) za řemeslníka; karta ceny (věta základ neříká) a karta jiné firmy čekají dál | beze změny |
 * | první položka → „s DPH“ → souhlas ťuknutím i větou s Face ID (review #2113 S1, L-B) | karta položky stažená s důvodem `price_basis_changed`; souhlas spustí tah sám, Bára v něm důvod má a novou kartu založí „… včetně DPH 21 %?“; po souhlasu položka potvrzená | čísla beze změny |
 * | po změně základu čeká karta s větou, která s novým základem platí (souběh, review #2113 L-A) | zůstane čekat; stáhne se jen karta se starou větou | beze změny |
 * | čeká karta základu, pak týž základ / základ, který už platí | stejná čekající karta / čekající se stáhne | beze změny |
 * | neplátce, základ beze změny, základ spolu s položkou nebo její změnou | dostane proč, karta nevznikne | beze změny |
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
        $call = ['price_list_item_id' => $id, 'name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, 'price_basis' => null, ...$input];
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

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 12 %?', suffix: EditPriceListItemTool::VAT_CHANGES), false])
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4000, 'reduced', PriceListItemState::Confirmed]]);
});

it('nepotvrzená položka beze změny: karta na položku, jak je', function () {
    $id = ($this->unconfirmed)();

    $result = ($this->edit)($id, ['unit_price' => 40]);

    expect($result)->toBe([CardInResults::said('Uložit do ceníku „Kotvení lišt“ za 40 Kč/m bez DPH, DPH 21 %?'), false])
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME)[0]['payload']['command']['input']['expected_version'])->toBe(1)
        ->and(($this->items)())->toBe([['Kotvení lišt', 'metre', 4000, 'standard', PriceListItemState::Unconfirmed]]);
});

it('potvrzená položka: změna sazby nebo názvu jde kartou s podpisem a platí až po souhlasu', function (array $input, string $text, array $after, string $vat) {
    $id = ($this->confirmed)();
    $before = ($this->items)();

    $result = ($this->edit)($id, $input);
    [$card] = ($this->cards)(EditConfirmedPriceListItemCommand::NAME);
    $waiting = ($this->items)();
    ($this->approve)($card);

    expect($result)->toBe([CardInResults::said($text, suffix: $vat), false])
        ->and($card['signed'])->toBeTrue()
        ->and($waiting)->toBe($before)
        ->and(($this->items)())->toBe([$after])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME)[0]['outcome'])->toBe(SettlementOutcome::Approved->value);
})->with([
    'sazba' => [['vat_code' => 'reduced'], 'Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m² bez DPH, DPH 12 %?', ['Pokládka vinylu', 'square_metre', 35000, 'reduced', PriceListItemState::Confirmed], EditPriceListItemTool::VAT_CHANGES],
    'název' => [['name' => 'Vinyl'], 'Změnit v ceníku „Pokládka vinylu“ na „Vinyl“ za 350 Kč/m² bez DPH, DPH 21 %?', ['Vinyl', 'square_metre', 35000, 'standard', PriceListItemState::Confirmed], ''],
    'jednotka s cenou' => [['unit' => 'metre', 'unit_price' => 120], 'Změnit v ceníku „Pokládka vinylu“ na 120 Kč/m bez DPH, DPH 21 %?', ['Pokládka vinylu', 'metre', 12000, 'standard', PriceListItemState::Confirmed], ''],
]);

it('potvrzená položka: co úpravou nejde, karta nevznikne a Bára dostane proč', function (array $input, string $said) {
    $id = ($this->confirmed)();
    ($this->confirmed)('Vinyl');
    $before = ($this->items)();

    $result = ($this->edit)($id, $input);

    expect($result)->toBe([EditPriceListItemTool::NOT_EDITED.$said, true])
        ->and(($this->items)())->toBe($before)
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME))->toBe([])
        ->and(($this->cards)(ChangePriceListItemPriceCommand::NAME))->toBe([]);
})->with([
    'jiná cena a k tomu název' => [['unit_price' => 380, 'name' => 'Vinylová podlaha'], EditPriceListItemTool::PRICE_WITH_MORE],
    'jiná cena a k tomu sazba' => [['unit_price' => 380, 'vat_code' => 'reduced'], EditPriceListItemTool::PRICE_WITH_MORE],
    'jednotka bez ceny' => [['unit' => 'metre'], 'Se změnou jednotky potřebuju i cenu v nové jednotce.'],
    'nic se nemění' => [['vat_code' => 'standard', 'unit_price' => 350], sprintf(EditPriceListItemTool::UNCHANGED, 'Pokládka vinylu', '350 Kč/m²')],
    'název jiné položky' => [['name' => 'Vinyl'], 'Tuhle položku se stejnou jednotkou už v ceníku máš.'],
]);

it('plátce s potvrzenou položkou bez sazby (po změně plátcovství): karta opraví sazbu na výchozí i bez řečené sazby', function () {
    PriceList::vatPayer($this->scene->company, false);
    $id = ($this->confirmed)(vat: null);
    PriceList::vatPayer($this->scene->company, true);

    $result = ($this->edit)($id, [], 'Oprav u vinylu DPH.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m² bez DPH, DPH 21 %?', suffix: EditPriceListItemTool::VAT_CHANGES), false])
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

it('neplátce s potvrzenou položkou se sazbou (po změně plátcovství): karta sazbu odebere i bez řečené sazby', function () {
    $id = ($this->confirmed)();
    PriceList::vatPayer($this->scene->company, false);

    $result = ($this->edit)($id, [], 'Oprav u vinylu DPH.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m², bez DPH?', suffix: EditPriceListItemTool::VAT_CHANGES), false])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME)[0]['payload']['command']['input'])
        ->toMatchArray(['vat_code' => null, 'unit_price' => null, 'expected_version' => 2]);
});

it('položku cizí firmy, ani nepotvrzenou, neopraví a Bára dostane, ať ji najde', function () {
    $foreign = Companies::create('Cizí podlahy');
    $id = PriceList::item($foreign);

    $result = ($this->edit)($id, ['unit_price' => 120]);

    expect($result)->toBe([EditPriceListItemTool::NOT_EDITED.ChangePriceListItemPriceTool::NOT_FOUND, true])
        ->and(array_map(fn (PriceListItem $item) => [$item->unit_price, $item->state, $item->version], PriceList::all($foreign->id)))
        ->toBe([[35000, PriceListItemState::Unconfirmed, 1]]);
});

it('potvrzená položka, jen jiná cena: karta změny ceny s podpisem i s povolenou oblastí, po souhlasu nová cena', function (bool $granted) {
    GrantedAreas::install($granted);
    $id = ($this->confirmed)();
    $before = ($this->items)();

    $result = ($this->edit)($id, ['unit_price' => 380], 'Vinyl už beru za 380.');
    [$card] = ($this->cards)(ChangePriceListItemPriceCommand::NAME);
    $waiting = ($this->items)();
    ($this->approve)($card);

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?'), false])
        ->and($card['payload']['command']['input'])->toEqual(['item_id' => $id, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'conversation'])
        ->and($card['signed'])->toBeTrue()
        ->and($waiting)->toBe($before)
        ->and(($this->items)())->toBe([['Pokládka vinylu', 'square_metre', 38000, 'standard', PriceListItemState::Confirmed]])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME))->toBe([]);
})->with([
    'bez povolené oblasti' => [false],
    'povolená oblast' => [true],
]);

it('jiná cena téže položky: nová karta změny ceny nahradí čekající', function () {
    $id = ($this->confirmed)();
    ($this->edit)($id, ['unit_price' => 380], 'Vinyl už beru za 380.');

    $result = ($this->edit)($id, ['unit_price' => 390], 'Ne, za 390.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 390 Kč za m²?', ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['unit_price'], $card['outcome']], ($this->cards)(ChangePriceListItemPriceCommand::NAME)))
        ->toBe([[38000, SettlementOutcome::Withdrawn->value], [39000, null]]);
});

it('úprava zpět na podobu, kterou položka má: čekající kartu změny téže položky stáhne, ať nejde omylem podepsat', function (string $command, array $change, array $back) {
    $id = ($this->confirmed)();
    $other = ($this->confirmed)('Montáž', 'hour', 55000);
    ($this->edit)($id, $change, 'Změň to.');
    ($this->edit)($other, ['name' => 'Montáž podlahy'], 'Montáž přejmenuj.');

    $result = ($this->edit)($id, $back, 'Ne, nech to, jak to je.');

    $of = fn (string $type, string $item): array => array_column(array_filter(($this->cards)($type), fn (array $card) => $card['payload']['command']['input']['item_id'] === $item), 'outcome');

    expect($result)->toBe([sprintf(EditPriceListItemTool::WITHDRAWN, 'Pokládka vinylu', '350 Kč/m²'), false])
        ->and($of($command, $id))->toBe([SettlementOutcome::Withdrawn->value])
        ->and($of(EditConfirmedPriceListItemCommand::NAME, $other))->toBe([null])
        ->and(($this->items)()[0])->toBe(['Pokládka vinylu', 'square_metre', 35000, 'standard', PriceListItemState::Confirmed]);
})->with([
    'karta úpravy názvu' => [EditConfirmedPriceListItemCommand::NAME, ['name' => 'Vinyl'], ['name' => 'Pokládka vinylu']],
    'karta změny ceny' => [ChangePriceListItemPriceCommand::NAME, ['unit_price' => 380], ['unit_price' => 350]],
]);

it('položka s nesedící sazbou a jen jiná cena: karta ceny a Bára dostane, ať sazbu opraví až po ní', function (bool $payerBefore) {
    PriceList::vatPayer($this->scene->company, $payerBefore);
    $id = ($this->confirmed)(vat: $payerBefore ? 'standard' : null);
    PriceList::vatPayer($this->scene->company, ! $payerBefore);

    $result = ($this->edit)($id, ['unit_price' => 380], 'Vinyl už beru za 380.');
    $again = ($this->edit)($id, ['unit_price' => 380], 'Vinyl je za 380.');

    expect($result)->toBe([CardInResults::said('Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?', suffix: EditPriceListItemTool::VAT_AFTER_PRICE), false])
        ->and($again[1])->toBeFalse()
        ->and(array_column(($this->cards)(ChangePriceListItemPriceCommand::NAME), 'outcome'))->toBe([null])
        ->and(($this->cards)(EditConfirmedPriceListItemCommand::NAME))->toBe([]);
})->with([
    'neplátce se stal plátcem' => [false],
    'plátce se stal neplátcem' => [true],
]);

it('úprava zpět stáhne jen karty toho, co se vrací: přejmenování a cena čekají každá zvlášť', function (array $back, array $withdrawn) {
    $id = ($this->confirmed)();
    ($this->edit)($id, ['name' => 'Vinyl'], 'Přejmenuj to na Vinyl.');
    ($this->edit)($id, ['unit_price' => 380], 'A dej tam 380.');

    $result = ($this->edit)($id, $back, 'Ne, tohle nech.');
    $outcomes = [
        EditConfirmedPriceListItemCommand::NAME => array_column(($this->cards)(EditConfirmedPriceListItemCommand::NAME), 'outcome'),
        ChangePriceListItemPriceCommand::NAME => array_column(($this->cards)(ChangePriceListItemPriceCommand::NAME), 'outcome'),
    ];

    expect($result)->toBe([sprintf(EditPriceListItemTool::WITHDRAWN, 'Pokládka vinylu', '350 Kč/m²'), false])
        ->and($outcomes)->toBe($withdrawn)
        ->and(($this->items)()[0])->toBe(['Pokládka vinylu', 'square_metre', 35000, 'standard', PriceListItemState::Confirmed]);
})->with([
    'cenu nech' => [['unit_price' => 350], [EditConfirmedPriceListItemCommand::NAME => [null], ChangePriceListItemPriceCommand::NAME => [SettlementOutcome::Withdrawn->value]]],
    'název nech' => [['name' => 'Pokládka vinylu'], [EditConfirmedPriceListItemCommand::NAME => [SettlementOutcome::Withdrawn->value], ChangePriceListItemPriceCommand::NAME => [null]]],
    'nech to celé' => [[], [EditConfirmedPriceListItemCommand::NAME => [SettlementOutcome::Withdrawn->value], ChangePriceListItemPriceCommand::NAME => [SettlementOutcome::Withdrawn->value]]],
]);

describe('základ cen (#526)', function () {
    beforeEach(function () {
        // Bára pošle jen základ cen, všechno ostatní null; vrátí výsledek nástroje [text, chyba].
        $this->basis = function (string $basis, array $more = [], string $said = 'Ceny mám s DPH.'): array {
            $call = ['price_list_item_id' => null, 'name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, 'price_basis' => $basis, ...$more];
            $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(EditPriceListItemTool::NAME, $call, id: 'call_basis'), Reply::withText('Hotovo.')]);
            Turns::drainEvents();
            [$text, $error] = ReplyTurns::results($model)[0];

            return [explode("\n\nV tomto tahu", $text)[0], $error];
        };
        $this->companyBasis = fn (): string => Companies::find($this->scene->company->id)->price_basis;
    });

    it('plátce: karta s Face ID, po souhlasu ceny s DPH, čísla v ceníku zůstanou a karty se starým základem se stáhnou', function () {
        ($this->confirmed)();
        $pending = ($this->unconfirmed)('Lišty', 'metre', 9000);
        ($this->edit)($pending, ['unit_price' => 95], 'Lišty jsou za 95.');

        $result = ($this->basis)('gross');
        [$card] = ($this->cards)(SetPriceBasisCommand::NAME);
        $before = ($this->companyBasis)();
        ($this->approve)($card);

        expect($result)->toBe([CardInResults::said('Brát ceny v ceníku jako ceny s DPH? Čísla zůstanou stejná, DPH se k nim už nepřipočítá.', suffix: sprintf(PriceBasisCard::MEANING, 's DPH')), false])
            ->and($card['signed'])->toBeTrue()
            ->and($card['payload']['command']['input'])->toMatchArray(['price_basis' => 'gross'])
            ->and($before)->toBe('net')
            ->and(($this->companyBasis)())->toBe('gross')
            ->and(($this->items)())->toBe([['Pokládka vinylu', 'square_metre', 35000, 'standard', PriceListItemState::Confirmed], ['Lišty', 'metre', 9500, 'standard', PriceListItemState::Unconfirmed]])
            ->and(array_column(($this->cards)(ConfirmPriceListItemCommand::NAME), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value]);
    });

    it('první položka, „s DPH“ a souhlas ťuknutím i větou: souhlas spustí tah, Bára dostane důvod stažení a kartu položky založí znovu s cenou včetně DPH', function (bool $bySentence) {
        $add = function (string $said): array {
            $call = ['name' => 'Lišty', 'unit' => 'metre', 'unit_price' => 40, 'vat_code' => null];
            $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(AddPriceListItemTool::NAME, $call, id: 'call_add'), Reply::withText('Hotovo.')]);
            Turns::drainEvents();

            return [ReplyTurns::results($model)[0][0], $model->prompts()[0]->system];
        };
        [$first] = $add('Dej do ceníku lišty 40 za metr.');
        ($this->basis)('gross');
        [$basisCard] = ($this->cards)(SetPriceBasisCommand::NAME);
        if ($bySentence) {
            // Věta u karty s podpisem jen požádá o Face ID; souhlas pak přijde z telefonu stejně jako ťuknutí.
            SentenceAnswers::turn($this, $this->scene, 'Jo, beru je s DPH.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $basisCard['id'], 'said' => 'Jo, beru je s DPH', 'answer' => ['decision' => 'approve']], id: 'call_answer'));
        }
        ($this->approve)($basisCard);
        // Výsledek karty základu spustí tah bez další zprávy řemeslníka; stažení karty položky je v rozhovoru vedle.
        $outcomes = array_values(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === ProposalOutcomeKind::NAME));

        // Důvod stažení má Bára v systému tahu; tady ho ukazuje tah její další zprávy.
        [, $system] = $add('Tak ty lišty.');
        $cards = ($this->cards)(ConfirmPriceListItemCommand::NAME);
        ($this->approve)($cards[1]);

        expect($first)->toContain(sprintf(AddPriceListItemTool::FIRST_ITEM, 'bez DPH'))
            ->and(array_column($outcomes, 1))->toEqualCanonicalizing([[SystemInput::STARTS_TURN => true], []])
            ->and($system)->toContain('"'.PriceBasisWithdrawal::NAME.'": {')->toContain('"item": "Lišty",')->toContain('"prices": "s DPH"')
            ->and(array_map(fn (array $card) => [$card['payload']['text'], $card['outcome']], $cards))->toBe([
                ['Uložit do ceníku „Lišty“ za 40 Kč/m bez DPH, DPH 21 %?', SettlementOutcome::Withdrawn->value],
                ['Uložit do ceníku „Lišty“ za 40 Kč/m včetně DPH 21 %?', null],
            ])
            ->and(($this->items)())->toBe([['Lišty', 'metre', 4000, 'standard', PriceListItemState::Confirmed]]);
    })->with(['ťuknutím' => [false], 'větou a Face ID' => [true]]);

    it('po souhlasu stáhne s důvodem karty, jejichž věta říká starý základ; kartu ceny a karty jiné firmy nechá', function () {
        $other = Companies::create('Novák střechy');
        PriceList::vatPayer($other, true);
        $card = fn (mixed $company, array $command): string => Proposals::approval($company, Proposals::room($company), $command, requiresSignature: true, text: null);
        $foreign = $card($other, PriceList::confirmCommand(CompanyActions::string(PriceList::add($other, 'Lišty', vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.')));
        $confirm = $card($this->scene->company, PriceList::confirmCommand(($this->unconfirmed)('Lišty')));
        $vinyl = ($this->confirmed)();
        $rename = $card($this->scene->company, ['type' => EditConfirmedPriceListItemCommand::NAME, 'input' => ['item_id' => $vinyl, 'expected_version' => 2, 'name' => 'Vinyl', 'unit' => 'square_metre', 'vat_code' => 'standard', 'unit_price' => null]]);
        $price = $card($this->scene->company, ['type' => ChangePriceListItemPriceCommand::NAME, 'input' => ['item_id' => $vinyl, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'conversation']]);

        ($this->basis)('gross');
        ($this->approve)(($this->cards)(SetPriceBasisCommand::NAME)[0]);
        $state = fn (mixed $company, string $id): array => [Proposals::load($company, $id)->status, Proposals::load($company, $id)->withdrawal];
        $because = fn (string $item): array => ['reason' => PriceBasisWithdrawal::NAME, 'facts' => ['item' => $item, 'prices' => 's DPH'], 'for' => Str::lower($this->scene->workerId)];

        expect(($this->companyBasis)())->toBe('gross')
            ->and($state($this->scene->company, $confirm))->toEqual([ProposalStatus::Withdrawn, $because('Lišty')])
            ->and($state($this->scene->company, $rename))->toEqual([ProposalStatus::Withdrawn, $because('Pokládka vinylu')])
            ->and($state($this->scene->company, $price))->toEqual([ProposalStatus::Pending, null])
            ->and($state($other, $foreign))->toEqual([ProposalStatus::Pending, null]);
    });

    it('po souhlasu nestáhne kartu, jejíž věta s novým základem platí (review #2113 L-A)', function () {
        $card = fn (string $name): string => Proposals::approval($this->scene->company, Proposals::room($this->scene->company), PriceList::confirmCommand(($this->unconfirmed)($name)), requiresSignature: true, text: null);
        $net = $card('Lišty');
        $gross = SetPriceBasis::direct('gross', Companies::find($this->scene->company->id)->version);
        PriceList::run($this->scene->company, $gross, $this->key->sign($gross->signedMessage($this->actor)), $this->actor);
        $withVat = $card('Kotvení');

        ($this->basis)('net', said: 'Ne, ceny mám bez DPH.');
        ($this->approve)(($this->cards)(SetPriceBasisCommand::NAME)[0]);
        $state = fn (string $id): array => [Proposals::load($this->scene->company, $id)->payload['text'], Proposals::load($this->scene->company, $id)->status];

        expect(($this->companyBasis)())->toBe('net')
            ->and($state($net))->toBe(['Uložit do ceníku „Lišty“ za 40 Kč/m bez DPH, DPH 21 %?', ProposalStatus::Pending])
            ->and($state($withVat))->toBe(['Uložit do ceníku „Kotvení“ za 40 Kč/m včetně DPH 21 %?', ProposalStatus::Withdrawn]);
    });

    it('týž základ znovu nic nového nezaloží; základ, který už platí, čekající kartu stáhne', function () {
        ($this->basis)('gross');
        ($this->basis)('gross', said: 'Vlastně ne, nech to s DPH.');
        $same = array_column(($this->cards)(SetPriceBasisCommand::NAME), 'outcome');

        $back = ($this->basis)('net', said: 'Ne, ceny mám bez DPH.');

        expect($same)->toBe([null])
            ->and($back)->toBe([sprintf(PriceBasisCard::WITHDRAWN, 'bez DPH'), false])
            ->and(array_column(($this->cards)(SetPriceBasisCommand::NAME), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value])
            ->and(($this->companyBasis)())->toBe('net');
    });

    it('neplátce, základ beze změny ani základ spolu s položkou kartu nezaloží', function (bool $payer, Closure $more, string $said) {
        PriceList::vatPayer($this->scene->company, $payer);

        expect(($this->basis)($payer ? 'net' : 'gross', $more->call($this)))->toBe([PriceBasisCard::NOT_CHANGED.$said, true])
            ->and(($this->cards)(SetPriceBasisCommand::NAME))->toBe([])
            ->and(($this->companyBasis)())->toBe('net');
    })->with([
        'neplátce' => [false, fn (): array => [], 'Firma není plátce DPH, ceny v ceníku jsou bez daně a základ ceny se jí netýká.'],
        'beze změny' => [true, fn (): array => [], 'Ceny v ceníku už takhle platí.'],
        's položkou' => [true, function (): array {
            $id = ($this->unconfirmed)();
            BlindFake::knows($id, 'položka ceníku z přípravy testu; Bára ji v rozhovoru najde přes search_records');

            return ['price_list_item_id' => $id];
        }, PriceBasisCard::ALONE],
        's cenou' => [true, fn (): array => ['unit_price' => 0], PriceBasisCard::ALONE],
    ]);
});
