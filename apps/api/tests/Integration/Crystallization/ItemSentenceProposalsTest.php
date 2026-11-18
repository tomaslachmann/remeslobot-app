<?php

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\PriceList;

/*
 * Návrh „Změň ceník“ z hotového bloku položky (#269) vzniká jen nad potvrzenou položkou: z nepotvrzené
 * se počítat nesmí (CONTEXT: Ceník) a příkaz stav položky nekontroluje. Přes API se nepotvrzené ID
 * do bloku nedostane, proto blok skládá přímo stabilizátor. Návrh vzniká jen z ceny, u které řemeslník
 * na otázku „Kterou cenu?“ zvolil změnu ceníku (`origin: price_list_change`, #1162); rozdíl ceny sám ne.
 */

uses(CleanDatabase::class);

beforeEach(fn () => PriceList::acceptSignatures());

/**
 * Návrhy modulu položky z bloku s řádky `$items` (ID položky ceníku → řečená cena za jednotku);
 * cena nese volbu `$choice`.
 *
 * @param  array<string, int>  $items
 * @param  array<string, string>  $choice
 * @return list<BlockProposal>
 */
function itemProposals(string $companyId, array $items, array $choice = ['origin' => 'price_list_change']): array
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('vinyl za tři sta osmdesát za metr');
    $run->apply(new Delta(ItemSentence::NAME, newRows: array_map(fn (string $itemId, int $amount) => new NewRow("t{$itemId}", [
        'item' => new SlotValue(['kind' => 'item', 'item_id' => $itemId, 'said_name' => 'vinyl']),
        'price' => new SlotValue($choice + ['kind' => 'price', 'amount' => $amount, 'relation' => 'per_unit']),
    ]), array_keys($items), $items)));

    return CompanyContext::run($companyId, fn () => app(SentenceKinds::class)->get(ItemSentence::NAME)->proposals($run->block()));
}

it('nepotvrzená položka s jinou cenou návrh nemá, potvrzená ano', function () {
    [$company] = Companies::two();
    $unconfirmed = PriceList::item($company, 'Lišty', 4000);
    $confirmed = PriceList::confirmedItem($company);

    expect(itemProposals($company->id, [$unconfirmed => 4500]))->toBe([])
        ->and(array_map(fn (BlockProposal $proposal) => $proposal->input['item_id'], itemProposals($company->id, [$confirmed => 38000])))->toBe([$confirmed]);
});

it('řečená cena jiná než ceník bez volby změny ceníku návrh nemá (#1162)', function (array $choice) {
    [$company] = Companies::two();
    $confirmed = PriceList::confirmedItem($company);

    expect(itemProposals($company->id, [$confirmed => 38000], $choice))->toBe([]);
})->with([
    'bez volby' => [[]],
    'jednorázově' => [['origin' => 'said']],
    'cena ceníku' => [['origin' => 'price_list']],
]);
