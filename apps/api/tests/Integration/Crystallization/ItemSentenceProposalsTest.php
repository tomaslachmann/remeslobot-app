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
 * do bloku nedostane, proto blok skládá přímo stabilizátor.
 */

uses(CleanDatabase::class);

beforeEach(fn () => PriceList::acceptSignatures());

/**
 * Návrhy modulu položky z bloku s řádky `$items` (ID položky ceníku → řečená cena za jednotku).
 *
 * @param  array<string, int>  $items
 * @return list<BlockProposal>
 */
function itemProposals(string $companyId, array $items): array
{
    $run = new DictationRun(...app(SentenceKinds::class)->all());
    $run->segment('vinyl za tři sta osmdesát za metr');
    $run->apply(new Delta(ItemSentence::NAME, newRows: array_map(fn (string $itemId, int $amount) => new NewRow("t{$itemId}", [
        'item' => new SlotValue(['kind' => 'item', 'item_id' => $itemId, 'said_name' => 'vinyl']),
        'price' => new SlotValue(['kind' => 'price', 'amount' => $amount, 'relation' => 'per_unit']),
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
