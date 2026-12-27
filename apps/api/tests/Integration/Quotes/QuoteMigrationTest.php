<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

const QUOTES_MIGRATION = '2026_12_28_000000_create_quotes';

const QUOTE_LINE_ITEM_MIGRATION = '2026_12_29_000000_add_price_list_item_to_quote_lines';

const QUOTE_DISCOUNT_LINES_MIGRATION = '2027_02_27_090000_quote_discount_lines';

it('migrace nabídky se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $before = Jobs::load($company, $job)->toArray();
    // Odstraní jen prázdné nové tabulky (i s pozdějšími migracemi, které na ně staví), pak nasadí tytéž
    // dopředné migrace na naplněný model.
    OwnerMigration::rollbackFrom(QUOTES_MIGRATION);
    OwnerMigration::restore();

    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()));

    expect($quote->ok())->toBeTrue()
        ->and(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(Quotes::revision($company, $quote->data['quote_id'])->revision_no)->toBe(1);
});

it('odkaz položky nabídky na ceník jde vrátit a znovu nasadit', function () {
    $company = Companies::create('Hájek');
    OwnerMigration::rollbackFrom(QUOTE_LINE_ITEM_MIGRATION);
    $without = Schema::connection(Connections::OWNER)->hasColumn('quote_lines', 'price_list_item_id');
    OwnerMigration::restore();
    $item = PriceList::item($company);

    $quote = CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $item),
    ], 'net', '2026-11-05')));

    expect($without)->toBeFalse()->and($quote->ok())->toBeTrue()
        ->and(Quotes::lines($company, $quote->data['quote_id'])[0]['price_list_item_id'])->toBe($item);
});

it('výčty v CHECKech nabídky se shodují s kódem', function () {
    expect(CheckConstraints::values('quotes_state_check'))->toBe(Quote::STATES)
        // Řádek slevy (#2444) je původ navíc: mezi původy položek, které smí přijít zvenčí, není.
        ->and(CheckConstraints::values('quote_lines_origin_check'))->toBe([...QuoteLine::ORIGINS, QuoteLine::DISCOUNT])
        ->and(CheckConstraints::values('quote_lines_unit_check'))->toEqualCanonicalizing(Unit::values());
});

/**
 * Nabídka plátce (20 × 350 Kč ve 21 %, 10 × 100 Kč ve 12 %; 9 590 Kč s DPH) se slevou 500 Kč s DPH zapsanou po staru do
 * cen položek (#2484 před 27. 12. 2026): ceny 331,75 a 94,79 Kč, cena před slevou ve sloupci `price_before_discount`.
 */
function legacyDiscountedQuote(object $company, bool $sent): string
{
    $content = new QuoteContent([
        new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 33175, 'standard', 'standard', 'said'),
        new QuoteLine('Montáž', '10.000', Unit::Piece, 9479, 'standard', 'reduced', 'said'),
    ], 'net', '2026-11-05', '2026-12-05');
    $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', $sent ? '777123456' : '777123457')), $content))->data['quote_id'];
    $owner = DB::connection(Connections::OWNER);
    $revision = $owner->table('quote_revisions')->where('quote_id', $quote)->value('id');
    $owner->table('quote_lines')->where('revision_id', $revision)->where('name', 'Obklad')->update(['price_before_discount' => 35000]);
    $owner->table('quote_lines')->where('revision_id', $revision)->where('name', 'Montáž')->update(['price_before_discount' => 10000]);
    if ($sent) {
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    }

    return $quote;
}

it('migrace slevy jako řádku: neodeslaná verze dostane ceny před slevou a řádky slevy, částka se nezmění; odeslaná zůstane', function () {
    $company = Companies::create('Hájek');
    $draft = legacyDiscountedQuote($company, sent: false);
    $sent = legacyDiscountedQuote($company, sent: true);
    $before = [Quotes::revision($company, $draft)->totals, Quotes::revision($company, $sent)->totals];

    OwnerMigration::down(QUOTE_DISCOUNT_LINES_MIGRATION);
    OwnerMigration::up(QUOTE_DISCOUNT_LINES_MIGRATION);

    $row = fn (array $line) => [$line['name'], $line['unit_price'], $line['price_before_discount'], $line['vat_code'], $line['origin']];
    $converted = Quotes::revision($company, $draft);
    // Sleva zůstává v tom, v čem byla v cenách položek: 365 + 52,10 Kč bez DPH; s DPH je to dál 500 Kč.
    expect(array_map($row, Quotes::lines($company, $draft)))->toBe([
        ['Obklad', 35000, null, 'standard', 'said'],
        ['Montáž', 10000, null, 'reduced', 'said'],
        ['Sleva 417,10 Kč bez DPH (21 %)', -36500, null, 'standard', 'discount'],
        ['Sleva 417,10 Kč bez DPH (12 %)', -5210, null, 'reduced', 'discount'],
    ])
        ->and([$converted->totals['base'], $converted->totals['vat'], $converted->totals['payable']])->toBe([758290, 150710, 909000])
        ->and([$before[0]['base'], $before[0]['vat'], $before[0]['payable']])->toBe([758290, 150710, 909000])
        ->and(count($converted->totals['lines']))->toBe(4)
        ->and($converted->discounts)->toEqual([['discount_amount' => 41710, 'vat' => 'without_vat', 'target' => 'quote']])
        // Odeslaná verze je neměnná: zůstane se sníženými cenami a bez řádků slevy.
        ->and(array_map($row, Quotes::lines($company, $sent)))->toBe([['Obklad', 33175, 35000, 'standard', 'said'], ['Montáž', 9479, 10000, 'reduced', 'said']])
        ->and(Quotes::revision($company, $sent)->totals)->toEqual($before[1])
        ->and(Quotes::revision($company, $sent)->discounts)->toBe([])
        // Klíč řádku dosavadních položek je jejich pořadí ve verzi; řádek slevy klíč nemá.
        ->and(array_column(Quotes::lines($company, $draft), 'line_key'))->toBe([1, 2, null, null])
        ->and(array_column(Quotes::lines($company, $sent), 'line_key'))->toBe([1, 2]);
});

it('migrace slevy jako řádku: sazba, ve které sleva nic nesnížila, řádek slevy nemá, a koncept, který nejde spočítat, nasazení neshodí', function () {
    $company = Companies::create('Hájek');
    $owner = DB::connection(Connections::OWNER);
    $legacy = function (string $phone) use ($company, $owner): string {
        $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', $phone)), new QuoteContent([
            new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 31500, 'standard', 'standard', 'said'),
            new QuoteLine('Doprava', '1.000', Unit::Piece, 50000, 'standard', 'reduced', 'said'),
        ], 'net', '2026-11-05', '2026-12-05')))->data['quote_id'];
        $owner->table('quote_lines')->where('revision_id', $owner->table('quote_revisions')->where('quote_id', $quote)->value('id'))->where('name', 'Obklad')->update(['price_before_discount' => 35000]);

        return $quote;
    };
    $one = $legacy('777123456');
    $broken = $legacy('777123457');
    // Množství, se kterým cena řádku přeteče: takový koncept spočítat nejde.
    $owner->table('quote_lines')->where('revision_id', $owner->table('quote_revisions')->where('quote_id', $broken)->value('id'))->where('name', 'Obklad')->update(['price_before_discount' => 9007199254740991]);
    $before = Quotes::revision($company, $one)->totals;
    $row = fn (array $line) => [$line['name'], $line['unit_price'], $line['price_before_discount'], $line['vat_code']];

    OwnerMigration::down(QUOTE_DISCOUNT_LINES_MIGRATION);
    OwnerMigration::up(QUOTE_DISCOUNT_LINES_MIGRATION);

    $converted = Quotes::revision($company, $one);
    expect(array_map($row, Quotes::lines($company, $one)))->toBe([['Obklad', 35000, null, 'standard'], ['Doprava', 50000, null, 'reduced'], ['Sleva 700 Kč bez DPH', -70000, null, 'standard']])
        ->and([$converted->totals['base'], $converted->totals['vat'], $converted->totals['payable']])->toBe([$before['base'], $before['vat'], $before['payable']])
        ->and(Quotes::load($company, $one)->version)->toBe(2)
        // Nespočitatelný koncept zůstal, jak byl, i s verzí.
        ->and(array_map($row, Quotes::lines($company, $broken)))->toBe([['Obklad', 31500, 9007199254740991, 'standard'], ['Doprava', 50000, null, 'reduced']])
        ->and(Quotes::load($company, $broken)->version)->toBe(1);
});

it('migrace slevy jako řádku: karta „Poslat nabídku?“ nad převedeným konceptem je zastaralá a sleva se z ní nezapíše podruhé', function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    ['token' => $token, 'company' => $id] = CompanyDetailsApi::owner($this);
    $company = Companies::find($id);
    // Před #2444: sleva 10 % snížila cenu položky na 315 Kč, cena před slevou je ve sloupci; karta má v náhledu 315 Kč.
    $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 31500, 'non_payer', null, 'said'),
    ], 'net', (string) $company->today(), (string) $company->today()->plusDays(30))))->data['quote_id'];
    DB::connection(Connections::OWNER)->table('quote_lines')->update(['price_before_discount' => 35000]);
    $preview = CompanyContext::run($company->id, fn (): array => app(QuoteSentCardPreview::class)->of(Quote::query()->findOrFail($quote), 'sms'));
    $card = Proposals::approval($company, Proposals::room($company), ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $quote, 'expected_version' => 1, 'channel' => 'sms', 'preview' => ['unsent' => null, ...$preview]]], text: null);

    OwnerMigration::down(QUOTE_DISCOUNT_LINES_MIGRATION);
    OwnerMigration::up(QUOTE_DISCOUNT_LINES_MIGRATION);

    // Řemeslník na staré kartě přepíše množství 20 → 21; telefon pošle cenu ze starého náhledu (po slevě).
    $lines = [['name' => 'Pokládka vinylu', 'quantity' => '21.000', 'unit' => 'square_metre', 'unit_price' => 31500, 'vat_code' => null]];
    $this->withToken($token)->putJson("/api/companies/{$company->id}/proposals/{$card}/lines", ['expected_version' => 1, 'lines' => $lines], IdempotencyKey::header(null))
        ->assertStatus(409)->assertJsonPath('code', 'conflict');

    // Bez posunuté verze by úprava prošla a sleva by se z 315 Kč odečetla znovu: 5 915 Kč místo 6 650 Kč.
    expect(Quotes::load($company, $quote)->version)->toBe(2)
        ->and(array_map(fn (array $line) => [$line['name'], $line['quantity'], $line['unit_price']], Quotes::lines($company, $quote)))->toBe([['Pokládka vinylu', '20.000', 35000], ['Sleva 700 Kč', '1.000', -70000]])
        ->and(Quotes::revision($company, $quote)->totals['payable'])->toBe(630000);
});

it('migrace klíčů řádků: položky na témže místě ve verzích téže nabídky mají týž klíč a nové klíče pokračují za nejvyšším', function () {
    $company = Companies::create('Hájek');
    $line = fn (string $name) => new QuoteLine($name, '1.000', Unit::Piece, 10000, 'non_payer', null, 'said');
    $content = fn (string ...$names) => new QuoteContent(array_map($line, array_values($names)), 'net', '2026-11-05', '2026-12-05');
    $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), $content('Obklad', 'Montáž')))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    // Koncept nad odeslanou verzí s položkou navíc; položky v něm klíč nenesou, jako před migrací.
    expect(CompanyActions::run($company, new EditQuote($quote, Quotes::load($company, $quote)->version, $content('Obklad', 'Montáž', 'Lišty')))->ok())->toBeTrue();

    OwnerMigration::down(QUOTE_DISCOUNT_LINES_MIGRATION);
    OwnerMigration::up(QUOTE_DISCOUNT_LINES_MIGRATION);

    $keys = fn (): array => CompanyContext::run($company->id, fn () => DB::table('quote_lines')->join('quote_revisions', 'quote_revisions.id', '=', 'quote_lines.revision_id')
        ->where('quote_revisions.quote_id', $quote)->orderBy('revision_no')->orderBy('position')->get(['revision_no', 'quote_lines.name', 'line_key'])->map(fn (object $row) => [$row->revision_no, $row->name, $row->line_key])->all());
    expect($keys())->toBe([[1, 'Obklad', 1], [1, 'Montáž', 2], [2, 'Obklad', 1], [2, 'Montáž', 2], [2, 'Lišty', 3]])
        ->and(Quotes::load($company, $quote)->last_line_key)->toBe(3);

    // Další položka dostane čtyřku, i když trojka mezitím z konceptu zmizela.
    $latest = Quotes::revision($company, $quote);
    $kept = CompanyContext::run($company->id, fn () => array_slice($latest->content()->lines, 0, 2));
    $edit = fn (array $lines) => CompanyActions::run($company, new EditQuote($quote, Quotes::load($company, $quote)->version, new QuoteContent($lines, 'net', '2026-11-05', '2026-12-05')));
    expect($edit($kept)->ok())->toBeTrue()
        ->and($edit([...$kept, $line('Doprava')])->ok())->toBeTrue()
        ->and(array_slice($keys(), 2))->toBe([[2, 'Obklad', 1], [2, 'Montáž', 2], [2, 'Doprava', 4]]);
});

it('migraci slevy jako řádku nejde vrátit, dokud nabídky řádky slev mají', function () {
    $company = Companies::create('Hájek');
    $content = Quotes::content()->withDiscounts([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), $content));

    expect(fn () => OwnerMigration::down(QUOTE_DISCOUNT_LINES_MIGRATION))->toThrow(RuntimeException::class, 'Nabídky mají řádky slev');
    expect(Schema::connection(Connections::OWNER)->hasColumn('quote_revisions', 'discounts'))->toBeTrue();
});
