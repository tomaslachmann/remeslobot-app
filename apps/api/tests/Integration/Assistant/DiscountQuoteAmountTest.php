<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountBases;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountSentences;
use App\Domain\Assistant\Tools\DiscountQuote\SaidDiscount;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Pdf\PrintedQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Sleva z nabídky v korunách řečená větou (`discount_quote`, #2444): táž cesta jako procenta
 * ({@see DiscountQuoteToolTest}), jiný je jen druh slevy. Sleva je řádek nabídky (zakladatel 27. 12. 2026); výpočet na
 * haléř drží `DiscountLinesTest`, slevu na položku, zrušení a úpravy nabídky se slevou `DiscountQuoteRowsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neplátce, „dej mu pětistovku dolů“ | nová verze s řádkem „Sleva 500 Kč“ a karta k odeslání; zákazník řádek po odeslání vidí v portálu i v PDF |
 * | plátce a neřekl, jestli s DPH | sleva je z ceny s DPH, na nic se neptá (zakladatel 27. 12. 2026: „Z ceny s DPH“); výslovně bez DPH ze základu |
 * | víc cen, ze kterých jde počítat | jako u procent: nezapíše se nic a Bára dostane částky ze všech |
 * | částka s haléři | vyjde přesně, nic se nenabízí místo ní |
 * | větší než cena, nula, záporná, tři desetinná místa, obojí nebo nic | nezapíše se nic a Bára dostane důvod |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    // Odeslaná nabídka s položkami `[množství, cena, režim, sazba]`; bez nich 20 m² po 350 Kč u neplátce.
    $this->newQuote = function (array $lines = [['20.000', 35000, 'non_payer', null]]): string {
        $content = new QuoteContent(array_map(fn (array $line) => new QuoteLine('Pokládka vinylu', $line[0], Unit::SquareMetre, $line[1], $line[2], $line[3], 'said'), $lines), 'net', '2026-11-05', (string) $this->company->today()->plusDays(30));
        $quote = (string) CompanyActions::run($this->company, new CreateQuote($this->scene->jobId, $content))->data['quote_id'];
        expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        BlindFake::knows($quote, 'quote_id z otázky zákazníka nebo z dřívějšího tahu');

        return $quote;
    };
    $this->quote = ($this->newQuote)();
    // Řemeslník řekne `$text` a Bára zavolá `discount_quote`; vrátí [výsledek pro model, chyba].
    $this->discount = function (mixed $amount, ?string $vat = null, ?string $from = null, mixed $percent = null, string $text = 'Dej mu pětistovku dolů.'): array {
        $model = TradesmanTurns::ask($this->scene, $text, [Reply::withToolCall(DiscountQuoteTool::NAME, discountAmountInput($this->quote, $amount, $vat, $from, $percent, $text), id: 'call_discount'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model))[0];
    };
    // Poslední verze nabídky: [číslo, základ, částka k úhradě, odeslaná].
    $this->revision = function (): array {
        $revision = Quotes::revision($this->company, $this->quote);

        return [$revision->revision_no, $revision->totals['base'], $revision->totals['payable'], $revision->sent_at !== null];
    };
    $this->send = fn () => expect(Quotes::run($this->company, SendQuote::direct($this->quote, Quotes::load($this->company, $this->quote)->version))->ok())->toBeTrue();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** @return array<string, mixed> */
function discountAmountInput(string $quote, mixed $amount, ?string $vat, ?string $from, mixed $percent, string $said): array
{
    return ['quote_id' => $quote, 'discount_percent' => $percent, 'discount_amount' => $amount, 'amount_vat' => $vat, 'line_key' => null, 'remove' => false, 'said' => $said, 'from' => $from];
}

/** Plátce: 7 000 Kč ve 21 % a 1 000 Kč ve 12 %, s DPH 9 590 Kč. */
const DISCOUNT_AMOUNT_PAYER = [['20.000', 35000, 'standard', 'standard'], ['10.000', 10000, 'standard', 'reduced']];

it('neplátce: nová verze s řádkem slevy a karta k odeslání; portál i PDF ukážou položku za původní cenu a pod ní slevu', function () {
    [$text, $error] = ($this->discount)(500);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, '500 Kč', '7 000 Kč', '6 500 Kč'))
        ->and(($this->revision)())->toBe([2, 650000, 650000, false])
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price'], $line['origin']], Quotes::lines($this->company, $this->quote)))->toBe([['Pokládka vinylu', 35000, 'said'], ['Sleva 500 Kč', -50000, 'discount']])
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->sole()->follows_id))->toBeNull();

    ($this->send)();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($this->company), $this->scene->jobId, Jobs::load($this->company, $this->scene->jobId)->customer_person_id);
    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Pokládka vinylu', '20 m²', '7 000 Kč', 'Sleva 500 Kč', '1 paušál', "\u{2212}500 Kč", 'Celkem k úhradě 6 500 Kč']);
    $printed = CompanyContext::run($this->company->id, fn () => PrintedQuote::of(Quotes::revision($this->company, $this->quote)));
    expect(json_encode($printed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain('Sleva 500 Kč')->toContain("7\u{a0}000")->toContain("6\u{a0}500")->toContain("\u{2212}500");
});

it('plátce: sleva v korunách je z ceny s DPH, bez DPH jen když to řekl', function (?string $vat, array $revision, array $rows, string $spoken, string $after) {
    $this->quote = ($this->newQuote)(DISCOUNT_AMOUNT_PAYER);

    [$text, $error] = ($this->discount)(500, $vat);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, $spoken, '9 590 Kč s DPH', $after))
        ->and(($this->revision)())->toBe($revision)
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price'], $line['vat_code']], array_slice(Quotes::lines($this->company, $this->quote), 2)))->toBe($rows);
})->with([
    'neřekl' => [null, [2, 758290, 909000, false], [['Sleva 500 Kč s DPH (21 %)', -36497, 'standard'], ['Sleva 500 Kč s DPH (12 %)', -5213, 'reduced']], '500 Kč', '9 090 Kč s DPH'],
    'bez DPH' => [Discount::WITHOUT_VAT, [2, 750000, 899063, false], [['Sleva 500 Kč bez DPH (21 %)', -43750, 'standard'], ['Sleva 500 Kč bez DPH (12 %)', -6250, 'reduced']], '500 Kč bez DPH', '8 990,63 Kč s DPH'],
]);

it('neplátce a model poslal „bez DPH“: sleva je prostě v korunách', function () {
    [$text, $error] = ($this->discount)(500, Discount::WITHOUT_VAT);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, '500 Kč', '7 000 Kč', '6 500 Kč'))
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'name'))->toBe(['Pokládka vinylu', 'Sleva 500 Kč']);
});

it('zákazník slevu už dostal: zeptá se s částkami ze všech cen a druhá sleva stojí vedle první', function () {
    ($this->discount)(500);
    ($this->send)();

    $unclear = ($this->discount)(1000, text: 'Dej mu tisícovku.');
    [, $error] = ($this->discount)(1000, from: DiscountBases::FROM_SENT, text: 'Z té dnešní.');

    expect($unclear)->toBe([sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '1 000 Kč', '7 000 Kč', '6 000 Kč').sprintf(DiscountSentences::BASES['sent'], '1 000 Kč', '6 500 Kč', '5 500 Kč')), true])
        ->and($error)->toBeFalse()
        ->and(($this->revision)())->toBe([3, 550000, 550000, false])
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price']], Quotes::lines($this->company, $this->quote)))->toBe([['Pokládka vinylu', 35000], ['Sleva 500 Kč', -50000], ['Sleva 1 000 Kč', -100000]]);
});

it('zákazník slevu už dostal a nová je větší než cena, kterou má teď: Bára to u té ceny řekne', function () {
    $this->quote = ($this->newQuote)([['1.000', 100000, 'standard', 'standard']]);
    ($this->discount)(110);
    ($this->send)();

    // Z ceny před slevou 1 210 − 1 150 = 60 Kč; z dnešních 1 100 Kč to nejde.
    [$text, $error] = ($this->discount)(1150, text: 'Dej mu jedenáct set padesát.');

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '1 150 Kč', '1 210 Kč s DPH', '60 Kč s DPH').sprintf(DiscountSentences::BASES['sent'], '1 150 Kč', '1 100 Kč s DPH', 'míň než nula, z téhle ceny to nejde')))
        ->and(($this->revision)()[0])->toBe(2);
});

it('částka s haléři vyjde přesně, i kde by ji ceny za jednotku nedaly', function () {
    $this->quote = ($this->newQuote)([['23.000', 35000, 'non_payer', null]]);

    [$text, $error] = ($this->discount)(500);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, '500 Kč', '8 050 Kč', '7 550 Kč'))
        ->and(($this->revision)())->toBe([2, 755000, 755000, false]);
});

it('když slevu zapsat nejde, nezapíše se nic a Bára dostane důvod', function (array $input, string $said) {
    expect(($this->discount)(...$input))->toBe([$said, true])
        ->and(($this->revision)())->toBe([1, 700000, 700000, true]);
})->with([
    'větší než cena' => [['amount' => 7000.01], DiscountQuoteTool::NOT_WRITTEN.'Sleva 7 000,01 Kč je větší než cena 7 000 Kč, ze které se odečítá.'],
    'nula' => [['amount' => 0], SaidDiscount::NO_AMOUNT],
    'záporná' => [['amount' => -500], SaidDiscount::NO_AMOUNT],
    'tři desetinná místa' => [['amount' => 500.125], SaidDiscount::NO_AMOUNT],
    'procenta i koruny' => [['amount' => 500, 'percent' => 10], SaidDiscount::ONE_KIND],
    'nic' => [['amount' => null], SaidDiscount::ONE_KIND],
]);

it('obnovený tah řekne totéž a nic nezdvojí', function () {
    [$first] = ($this->discount)(500);
    $turn = collect(Turns::all($this->company))->last();
    $record = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();

    $again = app(DiscountQuoteTool::class)->run(
        new ToolCall('call_discount', DiscountQuoteTool::NAME, json_encode(discountAmountInput($this->quote, 500, null, null, null, 'Dej mu pětistovku dolů.'), JSON_THROW_ON_ERROR)),
        new ToolRun($record, TurnKey::call($record->id, 1, 0), $this->scene->assistantFor()),
    );

    expect($again->isError)->toBeFalse()
        ->and(Str::startsWith($first, $again->text))->toBeTrue()
        ->and(($this->revision)())->toBe([2, 650000, 650000, false]);
});
