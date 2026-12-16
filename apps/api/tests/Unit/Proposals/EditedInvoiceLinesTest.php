<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Proposals\CardLines\Invoice\EditedInvoiceLines;
use App\Domain\Units\Unit;

/*
 * Položky konceptu faktury z úpravy na kartě (#1490): hodnoty z karty, původ a odkaz do ceníku z položky konceptu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | položka z ceníku, jiné množství | původ `price_list` i odkaz zůstanou |
 * | položka z ceníku, jiná cena | řečená cena (`said`), odkaz zůstane |
 * | položka z ceníku, jiná jednotka | řečená cena bez odkazu (jiná jednotka je jiná položka) |
 * | odhad sazby, stejný kód / jiná sazba | potvrzení: odhad odpadne a úprava je změna / odhad odpadne |
 * | jiný počet položek | `lines_count_changed` |
 * | stejné hodnoty / jiný název | beze změny / změna |
 */

const EDITED_ITEM = '0193b3c0-0000-7000-8000-000000000001';

function editedListedLine(): DraftLine
{
    return new DraftLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'reduced', 'price_list', EDITED_ITEM);
}

/**
 * @param  array<string, mixed>  $changes
 * @return array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null}
 */
function editedCardLine(array $changes = []): array
{
    return [...['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => 'square_metre', 'unit_price' => 35000, 'vat_code' => 'reduced'], ...$changes];
}

it('převede hodnoty z karty a podrží původ a odkaz do ceníku podle toho, co se změnilo', function (array $changes, array $expected) {
    $line = EditedInvoiceLines::of([editedListedLine()], [editedCardLine($changes)])[0];

    expect([$line->origin, $line->priceListItemId, $line->unit, $line->unitPrice, $line->quantity])->toBe($expected);
})->with([
    'jiné množství' => [['quantity' => '25'], ['price_list', EDITED_ITEM, Unit::SquareMetre, 35000, '25']],
    'jiná cena' => [['unit_price' => 40000], ['said', EDITED_ITEM, Unit::SquareMetre, 40000, '20']],
    'jiná jednotka' => [['unit' => 'lump_sum'], ['said', null, Unit::LumpSum, 35000, '20']],
]);

it('sazba z karty potvrdí odhad, i stejný kód: odhad odpadne a úprava je změna (review #2054)', function (?string $vat) {
    $stored = new DraftLine('baterie', '2', Unit::Piece, 140000, 'standard', 'said', null, true);
    $edited = EditedInvoiceLines::of([$stored], [['name' => 'baterie', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => 140000, 'vat_code' => $vat]]);

    expect([$edited[0]->vatCode, $edited[0]->vatEstimated, EditedInvoiceLines::changes([$stored], $edited)])->toBe([$vat, false, true]);
})->with([
    'stejný kód jako odhad' => ['standard'],
    'jiná sazba' => ['reduced'],
]);

it('jiný počet položek odmítne', function () {
    EditedInvoiceLines::of([editedListedLine()], [editedCardLine(), editedCardLine()]);
})->throws(Rejection::class, 'Na kartě jde položky jen upravit. Přidat nebo odebrat položku jde větou.');

it('pozná, jestli úprava něco mění', function (array $changes, bool $changed) {
    $stored = [editedListedLine()];

    expect(EditedInvoiceLines::changes($stored, EditedInvoiceLines::of($stored, [editedCardLine($changes)])))->toBe($changed);
})->with([
    'stejné hodnoty (20 a 20.000)' => [[], false],
    'jiný název' => [['name' => 'Pokládka vinylu v kuchyni'], true],
]);
