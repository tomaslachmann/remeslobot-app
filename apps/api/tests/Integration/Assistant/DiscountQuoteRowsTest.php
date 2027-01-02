<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountBases;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountSentences;
use App\Domain\Assistant\Tools\DiscountQuote\SaidDiscount;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

/*
 * Sleva jako řádek nabídky (zakladatel 27. 12. 2026, #2444) přes šev tahu s fake modelem: sleva na jednu položku,
 * zrušení slevy a úprava nabídky, která slevu už má. Že model položku pozná a pošle její řádek, měří eval. Firma je
 * neplátce; nabídka je „Obklad“ 20 m² po 350 Kč a „Montáž“ 10 ks po 100 Kč, 8 000 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „na obklad mu dej deset procent“ (`line_key` 1) | řádek „Sleva 10 % – Obklad“ hned pod obkladem, 7 300 Kč |
 * | jiná sleva na tutéž položku, dokud první neodešla | nahradí ji |
 * | sleva na položku a pak koruny nebo procenta z celé nabídky | obě zůstanou: ta z celé nabídky se počítá z ceny po slevě na položku; věta říká cenu před ní |
 * | další sleva po odeslané a „tu slevu zruš“ | zruší se jen sleva řečená naposled; u slevy, kterou zákazník už má, to Bára dostane výslovně |
 * | položka jen v rozpracované úpravě; položka na jiném místě než v odeslané verzi | sleva jde do verze, kde položka je, a na položku s tím klíčem |
 * | klíč položky jen z odeslané verze, když nabídka má rozpracovanou úpravu | nezapíše se nic, úprava zůstane; s klíčem z úpravy se sleva zapíše do ní |
 * | `line_key`, který položku verze neoznačuje | nezapíše se nic a Bára dostane důvod |
 * | dvě položky téhož názvu | slevu má ta s klíčem |
 * | úprava větou: přejmenování, vložená položka, jiné pořadí (položky s `line_key`) | sleva zůstane u své položky a řádek slevy má její nový název |
 * | úprava větou bez klíčů, nebo s klíči, které nesedí, u nabídky se slevou na položku | nezapíše se nic |
 * | „tu slevu zruš“ (`remove`) z celé nabídky i z položky | nová verze bez ní; když žádná není nebo přišla i výše slevy, nezapíše se nic |
 * | úprava nabídky větou po slevě v korunách / v procentech | koruny zůstanou, procenta se přepočtou |
 * | úprava, po které je sleva větší než cena | nezapíše se nic, Bára dostane důvod a co s tím |
 * | úprava bez položky, která měla slevu | sleva zmizí s položkou a Bára to řekne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    // Nabídka se slevami `$discounts`, odeslaná jen s `$sent`.
    $this->newQuote = function (array $discounts = [], bool $sent = false): string {
        $content = new QuoteContent([
            new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said', key: 1),
            new QuoteLine('Montáž', '10.000', Unit::Piece, 10000, 'non_payer', null, 'said', key: 2),
        ], 'net', (string) $this->company->today(), (string) $this->company->today()->plusDays(30), discounts: $discounts);
        $quote = (string) CompanyActions::run($this->company, new CreateQuote($this->scene->jobId, $content))->data['quote_id'];
        if ($sent) {
            expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        }
        BlindFake::knows($quote, 'quote_id z dřívějšího tahu');

        return $quote;
    };
    $this->quote = ($this->newQuote)();
    // Bára zavolá `$tool` se vstupem `$input`; vrátí [výsledek pro model, chyba].
    $this->call = function (string $tool, array $input, string $text): array {
        $model = TradesmanTurns::ask($this->scene, $text, [Reply::withToolCall($tool, $input, id: 'call_tool'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model))[0];
    };
    $this->discount = fn (array $input, string $text = 'Dej mu slevu.'): array => ($this->call)(DiscountQuoteTool::NAME, ['quote_id' => $this->quote, 'discount_percent' => null, 'discount_amount' => null, 'amount_vat' => null, 'line_key' => null, 'remove' => false, 'said' => $text, 'from' => null, ...$input], $text);
    // Úprava nabídky větou: úplný seznam položek `[název, množství, cena v Kč, klíč řádku]`; bez klíče je položka nová.
    $this->edit = fn (array $lines): array => ($this->call)(DraftQuoteTool::NAME, ['quote_id' => $this->quote, 'job_id' => null, 'name' => null, 'person_id' => null, 'valid_days' => null, 'lines' => array_map(fn (array $line) => ['name' => $line[0], 'quantity' => $line[1], 'unit' => 'piece', 'unit_price' => $line[2], 'price_list_item_id' => null, 'vat_code' => null, 'line_key' => $line[3] ?? null], $lines)], 'Uprav tu nabídku.');
    // Poslední verze: [číslo, k úhradě, řádky `[název, cena za jednotku]`, uložené slevy].
    $this->revision = function (): array {
        $revision = Quotes::revision($this->company, $this->quote);

        return [$revision->revision_no, $revision->totals['payable'], array_map(fn (array $line) => [$line['name'], $line['unit_price']], Quotes::lines($this->company, $this->quote)), count($revision->discounts)];
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const ROWS_ITEMS = [['Obklad', 35000], ['Montáž', 10000]];

it('sleva na jednu položku: řádek hned pod ní, počítaný jen z ní', function (array $input, string $spoken, array $row, int $payable, string $after) {
    [$text, $error] = ($this->discount)($input, 'Na obklad mu dej slevu.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, $spoken, '8 000 Kč', $after))
        ->and(($this->revision)())->toBe([1, $payable, [['Obklad', 35000], $row, ['Montáž', 10000]], 1]);
})->with([
    'deset procent' => [['discount_percent' => 10, 'line_key' => 1], '10 % na položku „Obklad“', ['Sleva 10 % – Obklad', -70000], 730000, '7 300 Kč'],
    'tři stovky' => [['discount_amount' => 300, 'line_key' => 1], '300 Kč na položku „Obklad“', ['Sleva 300 Kč – Obklad', -30000], 770000, '7 700 Kč'],
]);

it('jiná sleva na tutéž položku, dokud první neodešla, ji nahradí', function () {
    ($this->discount)(['discount_percent' => 10, 'line_key' => 1]);

    [, $error] = ($this->discount)(['discount_percent' => 15, 'line_key' => 1], 'Ne, patnáct.');

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 695000, [['Obklad', 35000], ['Sleva 15 % – Obklad', -105000], ['Montáž', 10000]], 1]);
});

it('sleva na položku a sleva z celé nabídky zůstanou obě: ta z celé nabídky se počítá z ceny po slevě na položku', function (array $whole, string $spoken, array $row, int $payable, string $after) {
    ($this->discount)(['discount_amount' => 300, 'line_key' => 2], 'Na montáž tři stovky.');

    [$text, $error] = ($this->discount)($whole, 'A ještě z celého.');

    // „Místo“ je cena před touhle slevou, tedy už po slevě na položku.
    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, $spoken, '7 700 Kč', $after))
        ->and(($this->revision)())->toBe([1, $payable, [['Obklad', 35000], ['Montáž', 10000], ['Sleva 300 Kč – Montáž', -30000], $row], 2]);
})->with([
    'koruny' => [['discount_amount' => 500], '500 Kč', ['Sleva 500 Kč', -50000], 720000, '7 200 Kč'],
    // 10 % ze 7 700 Kč, ne z 8 000 Kč.
    'procenta' => [['discount_percent' => 10], '10 %', ['Sleva 10 %', -77000], 693000, '6 930 Kč'],
]);

it('další sleva po té, kterou zákazník dostal: věta říká cenu před ní a „tu slevu zruš“ zruší jen tu poslední', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], sent: true);

    [$added] = ($this->discount)(['discount_amount' => 1000, 'from' => DiscountBases::FROM_SENT], 'Dej mu ještě tisícovku.');
    [$first] = ($this->discount)(['remove' => true], 'Tu druhou slevu zruš.');
    $afterFirst = ($this->revision)();
    [$second] = ($this->discount)(['remove' => true], 'Zruš i tu první.');

    expect($added)->toStartWith(sprintf(DiscountSentences::READY, '1 000 Kč', '7 500 Kč', '6 500 Kč'))
        ->and($first)->toStartWith(sprintf(DiscountSentences::REMOVED, '7 500 Kč'))
        ->and($first)->not->toContain('už dostal')
        ->and($afterFirst)->toBe([2, 750000, [['Obklad', 35000], ['Montáž', 10000], ['Sleva 500 Kč', -50000]], 1])
        // Slevu, kterou zákazník v nabídce už má, zruší taky, ale Bára se dozví, že o ni zákazník přijde.
        ->and($second)->toStartWith(sprintf(DiscountSentences::REMOVED, '8 000 Kč').sprintf(DiscountSentences::REMOVED_SENT, '500 Kč'))
        ->and(($this->revision)())->toBe([2, 800000, [['Obklad', 35000], ['Montáž', 10000]], 0]);
});

it('sleva na položku jde do verze, ve které položka je, a vždy na položku s tím klíčem', function () {
    $this->quote = ($this->newQuote)([], sent: true);
    // Rozpracovaná úprava nad odeslanou verzí: lišty navíc a první; obklad je v ní druhý.
    ($this->edit)([['Lišty', '1', 500], ['Obklad', '20', 350, 1], ['Montáž', '10', 100, 2]]);

    // Lišty jsou jen v rozpracované verzi: jiná cena, ze které by šlo počítat, není, a sleva se zapíše rovnou.
    [, $onlyUnsent] = ($this->discount)(['discount_percent' => 10, 'line_key' => 3], 'Na lišty deset procent.');
    $afterLists = ($this->revision)();
    // Obklad je v obou verzích: z rozpracované dostane slevu obklad, ne položka na druhém místě odeslané verze.
    [, $both] = ($this->discount)(['discount_percent' => 10, 'line_key' => 1, 'from' => DiscountBases::FROM_UNSENT], 'A na obklad taky.');

    expect([$onlyUnsent, $both])->toBe([false, false])
        ->and($afterLists)->toBe([2, 845000, [['Lišty', 50000], ['Sleva 10 % – Lišty', -5000], ['Obklad', 35000], ['Montáž', 10000]], 1])
        ->and(($this->revision)())->toBe([2, 775000, [['Lišty', 50000], ['Sleva 10 % – Lišty', -5000], ['Obklad', 35000], ['Sleva 10 % – Obklad', -70000], ['Montáž', 10000]], 2]);
});

it('další sleva na položku, kterou zákazník se slevou už má: výběr z cen říká, na kterou položku sleva je', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))], sent: true);

    $unclear = ($this->discount)(['discount_percent' => 15, 'line_key' => 1], 'Na obklad mu dej patnáct.');

    expect($unclear)->toBe([sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '15 % na položku „Obklad“', '8 000 Kč', '6 950 Kč').sprintf(DiscountSentences::BASES['sent'], '15 % na položku „Obklad“', '7 300 Kč', '6 355 Kč')), true]);
});

it('sleva na položku klíčem, který rozpracovaná úprava nemá: nezapíše se nic a úprava zůstane', function () {
    $this->quote = ($this->newQuote)([], sent: true);
    // Rozpracovaná úprava: obklad nahradila nová položka za 300 Kč (klíč 3), montáž zůstala; 7 000 Kč.
    ($this->edit)([['Obklad', '20', 300], ['Montáž', '10', 100, 2]]);
    $before = ($this->revision)();

    // Klíč 1 je obklad odeslané verze: sleva nesmí potichu vzít odeslanou verzi a rozpracovanou úpravu zahodit.
    $fromSent = ($this->discount)(['discount_percent' => 10, 'line_key' => 1], 'Na obklad deset procent.');
    $untouched = ($this->revision)();
    [$text, $error] = ($this->discount)(['discount_percent' => 10, 'line_key' => 3], 'Na obklad deset procent.');

    expect($fromSent)->toBe([sprintf(DiscountQuoteTool::NO_ITEM, '10 %'), true])
        ->and($untouched)->toBe($before)
        ->and($before)->toBe([2, 700000, [['Obklad', 30000], ['Montáž', 10000]], 0])
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, '10 % na položku „Obklad“', '7 000 Kč', '6 400 Kč'))
        ->and(($this->revision)())->toBe([2, 640000, [['Obklad', 30000], ['Sleva 10 % – Obklad', -60000], ['Montáž', 10000]], 1]);
});

it('klíč, který položku verze neoznačuje, slevu nedostane', function (int $key) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))], sent: true);
    $before = ($this->revision)();

    expect(($this->discount)(['discount_percent' => 10, 'line_key' => $key]))->toBe([sprintf(DiscountQuoteTool::NO_ITEM, '10 %'), true])
        ->and(($this->revision)())->toBe($before);
})->with(['klíč, který nabídka nikdy neměla' => [3], 'nula' => [0], 'pořadí řádku slevy místo klíče (řádek slevy klíč nemá)' => [7]]);

it('dvě položky téhož názvu: slevu dostane ta s klíčem, druhá ne', function () {
    ($this->edit)([['Obklad', '20', 350, 1], ['Obklad', '10', 100, 2]]);

    [, $error] = ($this->discount)(['discount_percent' => 10, 'line_key' => 2]);

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 790000, [['Obklad', 35000], ['Obklad', 10000], ['Sleva 10 % – Obklad', -10000]], 1]);
});

it('zrušení slevy: nová verze bez ní, ostatní slevy zůstanou', function (array $input, array $rows, int $payable, string $after) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], sent: true);

    [$text, $error] = ($this->discount)(['remove' => true, ...$input], 'Tu slevu zruš.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::REMOVED, $after))
        ->and(($this->revision)())->toBe([2, $payable, $rows, 1]);
})->with([
    'z celé nabídky' => [[], [['Obklad', 35000], ['Sleva 10 % – Obklad', -70000], ['Montáž', 10000]], 730000, '7 300 Kč'],
    'z položky' => [['line_key' => 1], [['Obklad', 35000], ['Montáž', 10000], ['Sleva 500 Kč', -50000]], 750000, '7 500 Kč'],
]);

it('zrušení, které nemá co zrušit nebo nese i výši slevy, nezapíše nic', function (array $input, string $reason) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = ($this->revision)();

    expect(($this->discount)(['remove' => true, ...$input], 'Tu slevu zruš.'))->toBe([$reason, true])
        ->and(($this->revision)())->toBe($before);
})->with([
    'položka slevu nemá' => [['line_key' => 1], DiscountQuoteTool::NO_DISCOUNT],
    'zrušit a zároveň deset procent' => [['discount_percent' => 10], SaidDiscount::REMOVE_ALONE],
]);

it('úprava nabídky větou po slevě: koruny zůstanou, procenta se přepočtou', function (AppliedDiscount $discount, array $row, int $payable) {
    $this->quote = ($this->newQuote)([$discount]);

    [$text, $error] = ($this->edit)([['Obklad', '20', 350, 1], ['Montáž', '10', 100, 2], ['Materiál', '1', 3000]]);

    expect($error)->toBeFalse()
        ->and($text)->not->toContain('Sleva na položku')
        ->and(($this->revision)())->toBe([1, $payable, [['Obklad', 35000], ['Montáž', 10000], ['Materiál', 300000], $row], 1]);
})->with([
    '500 Kč' => [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote), ['Sleva 500 Kč', -50000], 1050000],
    '10 %' => [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote), ['Sleva 10 %', -110000], 990000],
]);

it('úprava množství položky se slevou v procentech: sleva se přepočte z nové ceny položky', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    [, $error] = ($this->edit)([['Obklad', '30', 350, 1], ['Montáž', '10', 100, 2]]);

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 1045000, [['Obklad', 35000], ['Sleva 10 % – Obklad', -105000], ['Montáž', 10000]], 1]);
});

it('úprava, po které je sleva větší než cena: nezapíše se nic a Bára dostane důvod', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = ($this->revision)();

    $result = ($this->edit)([['Montáž', '3', 100, 2]]);

    expect($result)->toBe([QuoteJob::NOT_DRAFTED.'Sleva 500 Kč je větší než cena 300 Kč, ze které se odečítá.'.DraftQuoteTool::DISCOUNT_BLOCKS, true])
        ->and(($this->revision)())->toBe($before);
});

it('úprava bez položky, která měla slevu: sleva zmizí s ní a Bára to řekne', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);

    [$text, $error] = ($this->edit)([['Montáž', '10', 100, 2]]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(sprintf(DraftQuoteTool::DISCOUNTS_GONE, '10 % na položku „Obklad“'))
        ->and(($this->revision)())->toBe([1, 50000, [['Montáž', 10000], ['Sleva 500 Kč', -50000]], 1]);
});

it('úprava větou drží slevu u položky podle klíče řádku, ne podle názvu ani místa', function (array $lines, array $rows, int $payable) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    [$text, $error] = ($this->edit)($lines);

    // Položka pokračuje klíčem: ani po přejmenování Bára nedostane, že zmizela.
    expect($error)->toBeFalse()
        ->and($text)->not->toContain('Sleva na položku')->not->toContain('zmizely')
        ->and(($this->revision)())->toBe([1, $payable, $rows, 1]);
})->with([
    'přejmenování' => [[['Dlažba', '20', 350, 1], ['Montáž', '10', 100, 2]], [['Dlažba', 35000], ['Sleva 10 % – Dlažba', -70000], ['Montáž', 10000]], 730000],
    'položka vložená před ni' => [[['Lišty', '1', 500], ['Obklad', '20', 350, 1], ['Montáž', '10', 100, 2]], [['Lišty', 50000], ['Obklad', 35000], ['Sleva 10 % – Obklad', -70000], ['Montáž', 10000]], 780000],
    'změna pořadí' => [[['Montáž', '10', 100, 2], ['Obklad', '20', 350, 1]], [['Montáž', 10000], ['Obklad', 35000], ['Sleva 10 % – Obklad', -70000]], 730000],
    'jiná položka dostane její název' => [[['Podlaha', '20', 350, 1], ['Obklad', '10', 100, 2]], [['Podlaha', 35000], ['Sleva 10 % – Podlaha', -70000], ['Obklad', 10000]], 730000],
]);

it('klíč řádku se nevrací: nová položka po smazané dostane další číslo a slevu po ní nezdědí', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(2))]);
    ($this->edit)([['Obklad', '20', 350, 1]]);

    [, $error] = ($this->edit)([['Obklad', '20', 350, 1], ['Montáž', '10', 100]]);

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 800000, [['Obklad', 35000], ['Montáž', 10000]], 0])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'line_key'))->toBe([1, 3]);
});

it('nahradit všechny položky jedním voláním bez klíčů: u nabídky bez slevy na položku projde a Bára dostane, co zmizelo', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);

    [$text, $error] = ($this->edit)([['Pokládka', '1', 9000]]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(sprintf(DraftQuoteTool::REPLACED, 'Obklad, 20 m² × 350 Kč; Montáž, 10 ks × 100 Kč'))
        ->and(($this->revision)())->toBe([1, 850000, [['Pokládka', 900000], ['Sleva 500 Kč', -50000]], 1])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'line_key'))->toBe([3, null]);
});

it('položka přejmenovaná klíčem na název jiné, která z nabídky zmizela: zmizelou Bára dostane', function () {
    // Klíč 1 (obklad) se teď jmenuje „Montáž“ a původní montáž (klíč 2) v seznamu není.
    [$text, $error] = ($this->edit)([['Montáž', '20', 350, 1]]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(sprintf(DraftQuoteTool::REPLACED, 'Montáž, 10 ks × 100 Kč'))
        ->and(array_map(fn (array $line) => [$line['line_key'], $line['name']], Quotes::lines($this->company, $this->quote)))->toBe([[1, 'Montáž']]);
});

it('nahradit všechny položky u nabídky se slevou na položku: rada z odmítnutí vede ven', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    $rejected = ($this->edit)([['Pokládka', '1', 9000]]);
    // Rada: nejdřív zrušit slevu na položku, pak úpravu poslat znovu.
    [, $removeError] = ($this->discount)(['line_key' => 1, 'remove' => true], 'Tu slevu zruš.');
    [, $error] = ($this->edit)([['Pokládka', '1', 9000]]);

    expect($rejected)->toBe([DraftQuoteTool::KEYS_FOR_DISCOUNT, true])
        ->and(DraftQuoteTool::KEYS_FOR_DISCOUNT)->toEndWith('Když v nabídce nemá zůstat žádná dosavadní položka, zruš nejdřív slevu na položku přes discount_quote (remove true s jejím line_key) a pak pošli úpravu znovu.')
        ->and([$removeError, $error])->toBe([false, false])
        ->and(($this->revision)())->toBe([1, 900000, [['Pokládka', 900000]], 0]);
});

it('přijatá nabídka se slevou na položku, úprava bez klíčů: Bára dostane rovnou, že přijatou nabídku upravit nejde', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))], sent: true);
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);
    $before = ($this->revision)();

    expect(($this->edit)([['Dlažba', '20', 350], ['Montáž', '10', 100]]))->toBe([DraftQuoteTool::CLOSED, true])
        ->and(($this->revision)())->toBe($before);
});

it('zrušení jedné ze dvou stejných slev, které zákazník už má: Bára dostane, že o jednu přijde', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], sent: true);

    [$text, $error] = ($this->discount)(['remove' => true], 'Tu druhou slevu zruš.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::REMOVED, '7 500 Kč').sprintf(DiscountSentences::REMOVED_SENT, '500 Kč'))
        ->and(($this->revision)())->toBe([2, 750000, [['Obklad', 35000], ['Montáž', 10000], ['Sleva 500 Kč', -50000]], 1]);
});

it('úprava větou s klíči, které nesedí, nebo bez klíčů u nabídky se slevou na položku nezapíše nic', function (array $lines, string $reason) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);
    $before = ($this->revision)();

    expect(($this->edit)($lines))->toBe([$reason, true])
        ->and(($this->revision)())->toBe($before);
})->with([
    'bez klíčů' => [[['Dlažba', '20', 350], ['Montáž', '10', 100]], DraftQuoteTool::KEYS_FOR_DISCOUNT],
    'klíč, který nabídka nemá' => [[['Obklad', '20', 350, 1], ['Montáž', '10', 100, 5]], DraftQuoteTool::LINE_KEYS],
    'týž klíč u dvou položek' => [[['Obklad', '20', 350, 1], ['Montáž', '10', 100, 1]], DraftQuoteTool::LINE_KEYS],
]);
