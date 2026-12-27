<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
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
 * ({@see DiscountQuoteToolTest}), jiný je jen druh slevy. Výpočet na haléř drží `AmountDiscountTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neplátce, „dej mu pětistovku dolů“ | nová verze a karta k odeslání, zákazník ji po odeslání vidí v portálu i v PDF |
 * | plátce a neřekl, jestli s DPH | nezapíše se nic, Bára dostane obě částky; s `amount_vat` se zapíše |
 * | víc cen, ze kterých jde počítat | jako u procent; u plátce k tomu obě částky podle DPH |
 * | částka na haléř nevyjde | nezapíše se nic, Bára dostane blízkou, která vyjde; ta projde |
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
    return ['quote_id' => $quote, 'discount_percent' => $percent, 'discount_amount' => $amount, 'amount_vat' => $vat, 'said' => $said, 'from' => $from];
}

/** Plátce: 7 000 Kč ve 21 % a 1 000 Kč ve 12 %, s DPH 9 590 Kč. */
const DISCOUNT_AMOUNT_PAYER = [['20.000', 35000, 'standard', 'standard'], ['10.000', 10000, 'standard', 'reduced']];

it('neplátce: nová verze o pětistovku levnější a karta k odeslání; portál i PDF ukážou snížené ceny', function () {
    [$text, $error] = ($this->discount)(500);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountQuoteTool::READY, '500 Kč', '7 000 Kč', '6 500 Kč'))
        ->and(($this->revision)())->toBe([2, 650000, 650000, false])
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->sole()->follows_id))->toBeNull();

    ($this->send)();
    $token = app(PortalLinks::class)->issue(Rules::tradesman($this->company), $this->scene->jobId, Jobs::load($this->company, $this->scene->jobId)->customer_person_id);
    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Pokládka vinylu', '20 m²', '6 500 Kč', 'Celkem k úhradě 6 500 Kč']);
    $printed = CompanyContext::run($this->company->id, fn () => PrintedQuote::of(Quotes::revision($this->company, $this->quote)));
    expect(json_encode($printed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain('325')->toContain("6\u{a0}500")->not->toContain("7\u{a0}000");
});

it('plátce a neřekl, jestli s DPH: nic se nezapíše, vybere řemeslník', function (string $vat, array $revision, string $spoken, string $after) {
    $this->quote = ($this->newQuote)(DISCOUNT_AMOUNT_PAYER);

    $unclear = ($this->discount)(500);
    $between = ($this->revision)();
    [$text, $error] = ($this->discount)(500, $vat);

    expect($unclear)->toBe([sprintf(DiscountQuoteTool::WHICH_VAT, sprintf(DiscountQuoteTool::READINGS['with_vat'], '9 590 Kč s DPH', '9 090 Kč s DPH').sprintf(DiscountQuoteTool::READINGS['without_vat'], '9 590 Kč s DPH', '8 990,64 Kč s DPH')), true])
        ->and($between)->toBe([1, 800000, 959000, true])
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountQuoteTool::READY, $spoken, '9 590 Kč s DPH', $after))
        ->and(($this->revision)())->toBe($revision);
})->with([
    's DPH' => [Discount::WITH_VAT, [2, 758290, 909000, false], '500 Kč', '9 090 Kč s DPH'],
    'bez DPH' => [Discount::WITHOUT_VAT, [2, 750000, 899064, false], '500 Kč bez DPH', '8 990,64 Kč s DPH'],
]);

it('zákazník slevu už dostal: zeptá se s částkami ze všech cen, u neplátce bez otázky na DPH', function () {
    ($this->discount)(500);
    ($this->send)();

    $unclear = ($this->discount)(1000, text: 'Dej mu tisícovku.');
    [, $error] = ($this->discount)(1000, from: DiscountQuoteTool::FROM_SENT, text: 'Z té dnešní.');

    expect($unclear)->toBe([sprintf(DiscountQuoteTool::WHICH, sprintf(DiscountQuoteTool::BASES['original'], '7 000 Kč', '6 000 Kč').sprintf(DiscountQuoteTool::BASES['sent'], '6 500 Kč', '5 500 Kč')), true])
        ->and($error)->toBeFalse()
        ->and(($this->revision)())->toBe([3, 550000, 550000, false]);
});

it('zákazník slevu už dostal a u plátce není jasná ani daň: zeptá se na obojí najednou', function () {
    $this->quote = ($this->newQuote)([['1.000', 100000, 'standard', 'standard']]);
    ($this->discount)(110, Discount::WITH_VAT);
    ($this->send)();

    // Z ceny před slevou 1 210 − 1 100 = 110 Kč, ze základu nic nezbude; z dnešních 1 100 Kč zbude nula, ze základu nejde.
    [$text, $error] = ($this->discount)(1100, text: 'Dej mu jedenáct set.');

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(DiscountQuoteTool::WHICH, sprintf(DiscountQuoteTool::BASES['original'], '1 210 Kč s DPH', 'with_vat 110 Kč s DPH, without_vat míň než nula, z téhle ceny to nejde').sprintf(DiscountQuoteTool::BASES['sent'], '1 100 Kč s DPH', 'with_vat 0 Kč, without_vat míň než nula, z téhle ceny to nejde').DiscountQuoteTool::AND_VAT))
        ->and(($this->revision)()[0])->toBe(2);
});

it('částka na haléř nevyjde: nic se nezapíše a Bára dostane blízkou, která projde', function () {
    $this->quote = ($this->newQuote)([['23.000', 35000, 'non_payer', null]]);

    $inexact = ($this->discount)(500);
    $between = ($this->revision)();
    [$text, $error] = ($this->discount)(500.02, text: 'Jo, takhle může být.');

    expect($inexact)->toBe([sprintf(DiscountQuoteTool::INEXACT, '500 Kč', '500,02 Kč', '8 050 Kč', '7 549,98 Kč', '500.02'), true])
        ->and($between[0])->toBe(1)
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountQuoteTool::READY, '500,02 Kč', '8 050 Kč', '7 549,98 Kč'))
        ->and(($this->revision)())->toBe([2, 754998, 754998, false]);
});

it('když slevu zapsat nejde, nezapíše se nic a Bára dostane důvod', function (array $input, string $said) {
    expect(($this->discount)(...$input))->toBe([$said, true])
        ->and(($this->revision)())->toBe([1, 700000, 700000, true]);
})->with([
    'větší než cena' => [['amount' => 7000.01], DiscountQuoteTool::NOT_WRITTEN.'Sleva 7 000,01 Kč je větší než cena nabídky 7 000 Kč.'],
    'nula' => [['amount' => 0], SaidDiscount::NO_AMOUNT],
    'záporná' => [['amount' => -500], SaidDiscount::NO_AMOUNT],
    'tři desetinná místa' => [['amount' => 500.125], SaidDiscount::NO_AMOUNT],
    'procenta i koruny' => [['amount' => 500, 'percent' => 10], SaidDiscount::ONE_KIND],
    'nic' => [['amount' => null], SaidDiscount::ONE_KIND],
    'menší, než ceny za jednotku umí' => [['amount' => 0.01], sprintf(DiscountQuoteTool::IMPOSSIBLE, '0,01 Kč')],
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
