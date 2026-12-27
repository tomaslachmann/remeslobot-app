<?php

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;

/*
 * Víc řádků konceptu na tutéž položku ceníku, která byla mezitím vyřazená (#524): který řádek konceptu je který řádek
 * volání. Řádek smí převzít jen to, co je jednoznačně jeho; jinak se nástroj zeptá na to, co opravdu chybí.
 *
 * | Vstup | Výsledek |
 * |---|---|
 * | ostatní řádky opsané, jeden odebraný, přesunutý, přejmenovaný nebo s jiným množstvím | drží svou cenu |
 * | víc řádků změněných najednou a neřečená cena, která by podle řádku byla jiná | „chybí cena“ |
 * | cena řečená, neřečená sazba, která by podle řádku byla jiná | otázka na sazbu |
 * | neřečená sazba, která je u jednoho řádku jen odhad a u druhého ne | otázka na sazbu |
 * | řádek navíc s názvem, který v konceptu není | neznámá položka je on, ne řádek konceptu |
 * | jakékoli pořadí řádků konceptu i volání | týž výsledek |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    [$this->company] = Companies::two();
    PriceList::vatPayer($this->company, true);
    $this->item = (string) PriceList::add($this->company, vatCode: 'standard')->data['item_id'];
    PriceList::confirm($this->company, $this->item);
    expect(PriceList::retire($this->company, $this->item)->ok())->toBeTrue();
    // Řádek konceptu [název, množství, cena v Kč, sazba, původ, sazba je odhad].
    $this->stored = fn (array $line): DraftLine => new DraftLine($line[0], $line[1].'.000', Unit::SquareMetre, $line[2] * 100, $line[3] ?? 'standard', $line[4] ?? 'said', $this->item, $line[5] ?? false);
    // Řádek volání [název, množství, cena v Kč, sazba, cena je s DPH].
    $this->said = fn (array $line): array => ['name' => $line[0], 'quantity' => (string) $line[1], 'unit' => null, 'unit_price' => $line[2] ?? null, 'price_list_item_id' => $this->item, 'vat_code' => $line[3] ?? null, 'unit_price_with_vat' => $line[4] ?? false];
    // Řádky po úpravě jako [název, množství, cena v Kč, sazba, původ, sazba je odhad], nebo odmítnutí [kód, text].
    $this->revise = fn (array $draft, array $said): array => CompanyContext::run($this->company->id, function () use ($draft, $said): array {
        try {
            return array_map(
                fn (DraftLine $line) => [$line->name, (int) $line->quantity, $line->unitPrice / 100, $line->vatCode, $line->origin, $line->vatEstimated],
                SaidInvoiceLines::from(array_map($this->said, $said), array_map($this->stored, $draft)),
            );
        } catch (Rejection $rejection) {
            return ['rejected' => $rejection->reasonCode, 'text' => $rejection->getMessage()];
        }
    });
});

/**
 * Náhodný koncept a volání: řádky opsané, upravené, vynechané i přidané, s cenou a sazbou řečenou jen někdy.
 *
 * @return array{list<array<int, mixed>>, list<array<int, mixed>>}
 */
function randomRevision(Randomizer $random): array
{
    $one = fn (array $values) => $values[$random->getInt(0, count($values) - 1)];
    $draft = $said = [];
    foreach (range(1, $random->getInt(2, 4)) as $ignored) {
        $line = [$one(['A', 'A', 'B']), $one([2, 5, 12]), $one([300, 350]), $one(['standard', 'standard', 'reduced']), $one(['said', 'price_list'])];
        $draft[] = $line;
        if ($random->getInt(1, 8) > 1) {
            $change = $random->getInt(1, 8);
            $said[] = [
                $change === 1 ? 'Z' : $line[0],
                $change === 2 ? $one([2, 5, 7]) : $line[1],
                $change === 3 ? $one([300, 400]) : $one([null, null, $line[2]]),
                $one([null, null, null, $line[3]]),
            ];
        }
    }
    if ($said === [] || $random->getInt(1, 12) === 1) {
        $said[] = [$one(['A', 'Z']), $one([2, 9]), $one([null, 300])];
    }

    return [$draft, $random->shuffleArray($said)];
}

/**
 * Nezávislá kontrola hrubou silou: všechna přiřazení řádků volání řádkům konceptu jedna k jedné, ve kterých je nejvíc
 * opisů a pak nejvíc stejných názvů.
 *
 * @param  list<array<int, mixed>>  $draft
 * @param  list<array<int, mixed>>  $said
 * @return list<list<int>>
 */
function likeliestPairings(array $draft, array $said): array
{
    $pairings = [[]];
    foreach ($said as $ignored) {
        $longer = [];
        foreach ($pairings as $pairing) {
            foreach (array_diff(array_keys($draft), $pairing) as $from) {
                $longer[] = [...$pairing, $from];
            }
        }
        $pairings = $longer;
    }
    $scores = array_map(function (array $pairing) use ($draft, $said): int {
        $score = 0;
        foreach ($pairing as $to => $from) {
            [$name, $quantity, $price, $vat] = [...$said[$to], null, null];
            $named = $name === $draft[$from][0];
            $copy = $named && $quantity === $draft[$from][1] && in_array($price, [null, $draft[$from][2]], true) && in_array($vat, [null, $draft[$from][3]], true);
            $score += ($copy ? 100 : 0) + ($named ? 1 : 0);
        }

        return $score;
    }, $pairings);

    return array_values(array_intersect_key($pairings, array_filter($scores, fn (int $score) => $score === max($scores))));
}

it('řádek drží cenu svého řádku konceptu, nebo se nástroj zeptá na to, co chybí', function (array $draft, array $said, array|string $expected) {
    foreach ([$draft, array_reverse($draft)] as $stored) {
        foreach ([false, true] as $reversed) {
            $result = ($this->revise)($stored, $reversed ? array_reverse($said) : $said);
            if (is_string($expected)) {
                expect($result['text'] ?? 'prošlo')->toContain($expected);
            } else {
                expect(array_map(fn (array $line) => [$line[2], $line[3], $line[4]], $reversed ? array_reverse($result) : $result))->toBe($expected);
            }
        }
    }
})->with(function () {
    $two = [['X', 2, 300], ['X', 12, 350, 'standard', 'price_list']];
    $named = [['A', 2, 300], ['B', 12, 350, 'standard', 'price_list']];
    $rates = [['X', 2, 300], ['X', 12, 350, 'reduced', 'price_list']];
    [$small, $large] = [[300, 'standard', 'said'], [350, 'standard', 'price_list']];

    return [
        'kolo 1: odebraný řádek' => [$two, [['X', 12]], [$large]],
        'kolo 1: jiné pořadí' => [$two, [['X', 12], ['X', 2, 300]], [$large, $small]],
        'kolo 1: přejmenovaný řádek' => [$named, [['Z', 12], ['A', 2]], [$large, $small]],
        'kolo 2: cena jako u druhého řádku a nové množství' => [$two, [['X', 12, 300], ['X', 5]], 'chybí cena.'],
        'kolo 2: zrcadlově' => [$two, [['X', 2, 350], ['X', 9]], 'chybí cena.'],
        'kolo 2: cena řečená, sazba ne' => [$rates, [['X', 20, 400]], 'jestli je u těch položek základní, nebo snížená sazba'],
        'kolo 2: cena s DPH, sazba ne' => [$rates, [['X', 20, 400, null, true]], 'cenu s DPH přepočítá nástroj na cenu bez DPH až podle sazby'],
        'cena ani sazba řečená: napřed cena' => [$rates, [['X', 20]], 'chybí cena.'],
        'cena stejná, sazby různé: jen sazba' => [[['X', 2, 300], ['X', 12, 300, 'reduced']], [['X', 20]], 'jestli je u těch položek základní, nebo snížená sazba'],
        'sazba stejná, jen u jednoho řádku odhad' => [[['X', 2, 300], ['X', 12, 300, 'standard', 'said', true]], [['X', 20]], 'jestli je u těch položek základní, nebo snížená sazba'],
        'opis dvou řádků, které se liší jen odhadem sazby' => [[['X', 2, 300], ['X', 2, 300, 'standard', 'said', true]], [['X', 2]], 'jestli je u těch položek základní, nebo snížená sazba'],
        'cena i sazba řečená' => [$rates, [['X', 20, 400, 'reduced']], [[400, 'reduced', 'said']]],
        'nové množství jednoho řádku' => [$two, [['X', 2], ['X', 13]], [$small, $large]],
        'nová cena jednoho řádku' => [$two, [['X', 2], ['X', 12, 400]], [$small, [400, 'standard', 'said']]],
        'opis s cenou s DPH se pozná' => [$two, [['X', 30], ['X', 2, 363, null, true]], [$large, $small]],
        'řečená cena bez opory drží původ řádku se stejnou cenou' => [$two, [['X', 30, 350], ['X', 20, 300]], [$large, $small]],
        'jiné množství pozná název' => [$named, [['B', 7]], [$large]],
        'víc řádků volání se stejným názvem než v konceptu' => [$named, [['A', 5], ['A', 7]], 'chybí cena.'],
        'dva stejné řádky a změna třetího' => [[['X', 2, 300], ['X', 2, 300], ['X', 12, 350, 'standard', 'price_list']], [['X', 2], ['X', 2], ['X', 13]], [$small, $small, $large]],
        'opis s cenou zjednoznační opis bez ceny' => [[['X', 2, 300], ['X', 2, 350, 'standard', 'price_list']], [['X', 2], ['X', 2, 300]], [$large, $small]],
        'opis zjednoznačněný jiným opisem vedle upraveného řádku' => [[['X', 2, 300], ['X', 2, 350, 'standard', 'price_list'], ['X', 12, 400]], [['X', 2], ['X', 2, 300], ['X', 13]], [$large, $small, [400, 'standard', 'said']]],
        'množství změněné na množství jiného řádku' => [$two, [['X', 2], ['X', 2]], 'chybí cena.'],
        'řádek navíc' => [$two, [['X', 2], ['X', 12], ['X', 5]], 'v ceníku firmy ji nenajdu'],
        'řádek navíc, všechny změněné' => [$two, [['X', 3, 1], ['X', 5, 1], ['X', 7, 1]], 'v ceníku firmy ji nenajdu'],
    ];
});

it('odhad sazby řádku zůstane odhadem, dokud ji řemeslník neřekne', function () {
    $draft = [['X', 2, 300, 'standard', 'said', true]];

    expect(($this->revise)($draft, [['X', 5]]))->toBe([['X', 5, 300, 'standard', 'said', true]])
        ->and(($this->revise)($draft, [['X', 5, null, 'standard']]))->toBe([['X', 5, 300, 'standard', 'said', false]]);
});

it('neznámá položka je řádek s názvem, který v konceptu není, i když je ve volání první', function () {
    $draft = [['Dlažba', 2, 300]];

    expect(($this->revise)($draft, [['Obklad', 5], ['Dlažba', 3]])['text'])->toStartWith('Položka 1: v ceníku firmy ji nenajdu')
        ->and(($this->revise)($draft, [['Dlažba', 3], ['Obklad', 5]])['text'])->toStartWith('Položka 2: v ceníku firmy ji nenajdu')
        // Název opsaného řádku už je rozebraný: druhá dlažba je nová, změněný obklad v konceptu je.
        ->and(($this->revise)([...$draft, ['Obklad', 5, 350]], [['Dlažba', 2], ['Dlažba', 3], ['Obklad', 7]])['text'])->toStartWith('Položka 2: v ceníku firmy ji nenajdu');
});

it('různá jednotka řádků téže položky: řečená vybere řádek, neřečená se dořekne', function () {
    // Položka ceníku změnila jednotku mezi dvěma řádky konceptu.
    $draft = [($this->stored)(['X', 2, 300]), new DraftLine('X', '12.000', Unit::Metre, 30000, 'standard', 'said', $this->item)];
    $from = fn (array $draft, ?string $unit) => CompanyContext::run($this->company->id, fn () => SaidInvoiceLines::from([[...($this->said)(['X', 20]), 'unit' => $unit]], $draft));

    foreach ([$draft, array_reverse($draft)] as $stored) {
        expect($from($stored, 'metre')[0]->unit)->toBe(Unit::Metre)
            ->and(fn () => $from($stored, null))->toThrow(Rejection::class, 'chybí jednotka')
            ->and(fn () => $from($stored, 'piece'))->toThrow(Rejection::class, 'položka ceníku je v jednotce');
    }
});

it('firma, která přestala být plátcem, se na sazbu neptá', function () {
    PriceList::vatPayer($this->company, false);

    // Uložená sazba neplátci nepatří a řádek odmítne až ověření položky, ne otázka, na kterou nejde odpovědět.
    expect(($this->revise)([['X', 2, 300], ['X', 12, 300, 'reduced']], [['X', 20]])['rejected'])->not->toBe('vat_code_required');
});

it('náhodné úpravy: pořadí řádků nerozhoduje a převzatá cena i sazba je jednoznačná', function () {
    $random = new Randomizer(new Mt19937(524));
    $sorted = function (array $result): array {
        $lines = array_map(serialize(...), $result);
        sort($lines);

        return $lines;
    };
    $accepted = $rejected = 0;
    foreach (range(1, 250) as $ignored) {
        [$draft, $said] = randomRevision($random);
        $result = ($this->revise)($draft, $said);
        $case = json_encode([$draft, $said, $result], JSON_UNESCAPED_UNICODE);
        foreach ([array_reverse($draft), $random->shuffleArray($draft)] as $stored) {
            expect(($this->revise)($stored, $said))->toBe($result, "pořadí konceptu: {$case}");
        }
        foreach ([array_reverse($said), $random->shuffleArray($said)] as $sent) {
            $other = ($this->revise)($random->shuffleArray($draft), $sent);
            expect(isset($other['rejected']))->toBe(isset($result['rejected']), "pořadí volání: {$case}");
            if (! isset($result['rejected'])) {
                expect($sorted($other))->toBe($sorted($result), "pořadí volání: {$case}");
            }
        }
        if (isset($result['rejected'])) {
            $rejected++;

            continue;
        }
        $accepted++;
        foreach (likeliestPairings($draft, $said) as $pairing) {
            foreach ($pairing as $to => $from) {
                expect([$result[$to][2], $result[$to][3]])->toBe([$said[$to][2] ?? $draft[$from][2], $said[$to][3] ?? $draft[$from][3]], "cizí hodnota: {$case}");
            }
        }
    }
    // Generátor musí dávat obojí, jinak by test nic nehlídal.
    expect($accepted)->toBeGreaterThan(50)->and($rejected)->toBeGreaterThan(50);
});

it('náhodné úpravy: dotazování po odpovědích skončí a na totéž se nezeptá dvakrát', function () {
    $random = new Randomizer(new Mt19937(525));
    foreach (range(1, 150) as $ignored) {
        [$draft, $said] = randomRevision($random);
        $asked = [];
        while (in_array(($result = ($this->revise)($draft, $said))['rejected'] ?? null, ['invalid_document_line', 'vat_code_required'], true)) {
            preg_match('/^Položka (\d+):/u', $result['text'], $match);
            $index = (int) $match[1] - 1;
            $field = $result['rejected'] === 'vat_code_required' ? 3 : 2;
            // Hláška je pravdivá: ptá se jen na to, co volání neřeklo.
            expect($said[$index][$field] ?? null)->toBeNull(json_encode([$draft, $said, $result], JSON_UNESCAPED_UNICODE))
                ->and($asked)->not->toContain([$index, $field]);
            $asked[] = [$index, $field];
            $said[$index] = [$said[$index][0], $said[$index][1], $said[$index][2] ?? null, $said[$index][3] ?? null];
            $said[$index][$field] = $field === 3 ? 'reduced' : 420;
        }
        // Zbývá jen úspěch, nebo řádek navíc, který do ceníku odkazovat nesmí.
        expect($result['rejected'] ?? 'unknown_price_list_item')->toBe('unknown_price_list_item');
        expect(isset($result['rejected']))->toBe(count($said) > count($draft));
    }
});
