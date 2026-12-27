<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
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
 * | „na obklad mu dej deset procent“ (`line` 1) | řádek „Sleva 10 % – Obklad“ hned pod obkladem, 7 300 Kč |
 * | jiná sleva na tutéž položku, dokud první neodešla | nahradí ji |
 * | sleva na položku a pak koruny z celé nabídky | obě zůstanou: koruny se počítají z ceny po slevě na položku |
 * | sleva na položku a pak procenta z celé nabídky | nezapíše se nic: není jasné, z čeho se procenta počítají, Bára se zeptá |
 * | `line` mimo nabídku, nebo na řádku slevy | nezapíše se nic a Bára dostane důvod |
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
            new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said'),
            new QuoteLine('Montáž', '10.000', Unit::Piece, 10000, 'non_payer', null, 'said'),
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
    $this->discount = fn (array $input, string $text = 'Dej mu slevu.'): array => ($this->call)(DiscountQuoteTool::NAME, ['quote_id' => $this->quote, 'discount_percent' => null, 'discount_amount' => null, 'amount_vat' => null, 'line' => null, 'remove' => false, 'said' => $text, 'from' => null, ...$input], $text);
    // Úprava nabídky větou: úplný seznam položek `[název, množství, cena v Kč]`.
    $this->edit = fn (array $lines): array => ($this->call)(DraftQuoteTool::NAME, ['quote_id' => $this->quote, 'job_id' => null, 'name' => null, 'person_id' => null, 'valid_days' => null, 'lines' => array_map(fn (array $line) => ['name' => $line[0], 'quantity' => $line[1], 'unit' => 'piece', 'unit_price' => $line[2], 'price_list_item_id' => null, 'vat_code' => null], $lines)], 'Uprav tu nabídku.');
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
        ->and($text)->toStartWith(sprintf(DiscountQuoteTool::READY, $spoken, '8 000 Kč', $after))
        ->and(($this->revision)())->toBe([1, $payable, [['Obklad', 35000], $row, ['Montáž', 10000]], 1]);
})->with([
    'deset procent' => [['discount_percent' => 10, 'line' => 1], '10 % na položku „Obklad“', ['Sleva 10 % – Obklad', -70000], 730000, '7 300 Kč'],
    'tři stovky' => [['discount_amount' => 300, 'line' => 1], '300 Kč na položku „Obklad“', ['Sleva 300 Kč – Obklad', -30000], 770000, '7 700 Kč'],
]);

it('jiná sleva na tutéž položku, dokud první neodešla, ji nahradí', function () {
    ($this->discount)(['discount_percent' => 10, 'line' => 1]);

    [, $error] = ($this->discount)(['discount_percent' => 15, 'line' => 1], 'Ne, patnáct.');

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 695000, [['Obklad', 35000], ['Sleva 15 % – Obklad', -105000], ['Montáž', 10000]], 1]);
});

it('sleva na položku a koruny z celé nabídky zůstanou obě; procenta z celé nabídky vedle ní se nezapíšou', function () {
    ($this->discount)(['discount_amount' => 300, 'line' => 2], 'Na montáž tři stovky.');

    [, $crowns] = ($this->discount)(['discount_amount' => 500], 'A pětistovku z celého.');
    $both = ($this->revision)();
    $percent = ($this->discount)(['discount_percent' => 10], 'Místo pětistovky deset procent.');

    expect($crowns)->toBeFalse()
        ->and($both)->toBe([1, 720000, [['Obklad', 35000], ['Montáž', 10000], ['Sleva 300 Kč – Montáž', -30000], ['Sleva 500 Kč', -50000]], 2])
        ->and($percent)->toBe([DiscountQuoteTool::NOT_WRITTEN.'Sleva 10 % a sleva na položku dohromady nejdou: není jasné, jestli se má počítat z ceny před slevou na položku, nebo po ní.', true])
        ->and(($this->revision)())->toBe($both);
});

it('řádek, který položkou není, slevu nedostane', function (array $discounts, int $line, string $reason) {
    $this->quote = ($this->newQuote)($discounts, sent: true);
    $before = ($this->revision)();

    expect(($this->discount)(['discount_percent' => 10, 'line' => $line]))->toBe([$reason, true])
        ->and(($this->revision)())->toBe($before);
})->with([
    'řádek mimo nabídku' => [[], 3, sprintf(SaidDiscount::NO_LINE, 3)],
    'nultý řádek' => [[], 0, sprintf(SaidDiscount::NO_LINE, 0)],
    'řádek slevy' => [[new AppliedDiscount(new PercentDiscount(1000), new QuoteItem('Obklad'))], 2, sprintf(SaidDiscount::LINE_IS_DISCOUNT, 2, 'Sleva 10 % – Obklad')],
]);

it('zrušení slevy: nová verze bez ní, ostatní slevy zůstanou', function (array $input, array $rows, int $payable, string $after) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem('Obklad')), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], sent: true);

    [$text, $error] = ($this->discount)(['remove' => true, ...$input], 'Tu slevu zruš.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountQuoteTool::REMOVED, $after))
        ->and(($this->revision)())->toBe([2, $payable, $rows, 1]);
})->with([
    'z celé nabídky' => [[], [['Obklad', 35000], ['Sleva 10 % – Obklad', -70000], ['Montáž', 10000]], 730000, '7 300 Kč'],
    'z položky' => [['line' => 1], [['Obklad', 35000], ['Montáž', 10000], ['Sleva 500 Kč', -50000]], 750000, '7 500 Kč'],
]);

it('zrušení, které nemá co zrušit nebo nese i výši slevy, nezapíše nic', function (array $input, string $reason) {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = ($this->revision)();

    expect(($this->discount)(['remove' => true, ...$input], 'Tu slevu zruš.'))->toBe([$reason, true])
        ->and(($this->revision)())->toBe($before);
})->with([
    'položka slevu nemá' => [['line' => 1], DiscountQuoteTool::NO_DISCOUNT],
    'zrušit a zároveň deset procent' => [['discount_percent' => 10], SaidDiscount::REMOVE_ALONE],
]);

it('úprava nabídky větou po slevě: koruny zůstanou, procenta se přepočtou', function (AppliedDiscount $discount, array $row, int $payable) {
    $this->quote = ($this->newQuote)([$discount]);

    [$text, $error] = ($this->edit)([['Obklad', '20', 350], ['Montáž', '10', 100], ['Materiál', '1', 3000]]);

    expect($error)->toBeFalse()
        ->and($text)->not->toContain('Sleva na položku')
        ->and(($this->revision)())->toBe([1, $payable, [['Obklad', 35000], ['Montáž', 10000], ['Materiál', 300000], $row], 1]);
})->with([
    '500 Kč' => [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote), ['Sleva 500 Kč', -50000], 1050000],
    '10 %' => [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote), ['Sleva 10 %', -110000], 990000],
]);

it('úprava množství položky se slevou v procentech: sleva se přepočte z nové ceny položky', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem('Obklad'))]);

    [, $error] = ($this->edit)([['Obklad', '30', 350], ['Montáž', '10', 100]]);

    expect($error)->toBeFalse()
        ->and(($this->revision)())->toBe([1, 1045000, [['Obklad', 35000], ['Sleva 10 % – Obklad', -105000], ['Montáž', 10000]], 1]);
});

it('úprava, po které je sleva větší než cena: nezapíše se nic a Bára dostane důvod', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = ($this->revision)();

    $result = ($this->edit)([['Montáž', '3', 100]]);

    expect($result)->toBe([QuoteJob::NOT_DRAFTED.'Sleva 500 Kč je větší než cena 300 Kč, ze které se odečítá.'.DraftQuoteTool::DISCOUNT_BLOCKS, true])
        ->and(($this->revision)())->toBe($before);
});

it('úprava bez položky, která měla slevu: sleva zmizí s ní a Bára to řekne', function () {
    $this->quote = ($this->newQuote)([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem('Obklad')), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);

    [$text, $error] = ($this->edit)([['Montáž', '10', 100]]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(sprintf(DraftQuoteTool::DISCOUNTS_GONE, '10 % na položku „Obklad“'))
        ->and(($this->revision)())->toBe([1, 50000, [['Montáž', 10000], ['Sleva 500 Kč', -50000]], 1]);
});
