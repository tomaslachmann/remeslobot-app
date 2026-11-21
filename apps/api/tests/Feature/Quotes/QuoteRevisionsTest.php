<?php

use App\Domain\Actions\Outcome;
use App\Domain\Events\Schema\ForbiddenFields;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

it('upraví koncept na místě, po odeslání druhé verze vytvoří verzi 3 a zachová historii', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $first = Quotes::revision($company, $id);
    expect(Quotes::load($company, $id)->state)->toBe(Quote::DRAFT);
    $edited = CompanyActions::run($company, new EditQuote($id, 1, Quotes::content('První oprava')));
    expect($edited->data)->toMatchArray(['revision_no' => 1, 'revision_id' => $first->id, 'version' => 2]);

    Quotes::run($company, new SendQuote($id, 2));
    $firstSent = Quotes::revision($company, $id)->toArray();
    $firstLines = Quotes::lines($company, $id);
    CompanyActions::run($company, new EditQuote($id, 3, Quotes::content('Druhá verze')));
    Quotes::run($company, new SendQuote($id, 4));
    $second = Quotes::revision($company, $id);
    $secondSent = $second->toArray();
    $secondLines = Quotes::lines($company, $id);
    $result = CompanyActions::run($company, new EditQuote($id, 5, Quotes::content('Třetí verze')));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['quote_id' => $id, 'revision_no' => 3, 'version' => 6])
        // Rozpracovaná úprava stav nemění: zákazník dál vidí odeslanou verzi 2.
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::revision($company, $id)->sent_at)->toBeNull()
        ->and(Quotes::lines($company, $id)[0]['name'])->toBe('Třetí verze');
    CompanyContext::run($company->id, function () use ($first, $second, $firstSent, $secondSent, $firstLines, $secondLines) {
        expect(QuoteRevision::query()->findOrFail($first->id)->toArray())->toBe($firstSent)
            ->and(QuoteRevision::query()->findOrFail($second->id)->toArray())->toBe($secondSent)
            ->and($first->lines())->toBe($firstLines)
            ->and($second->lines())->toBe($secondLines);
    });
});

it('stejný klíč zopakuje editaci bez další verze nebo události', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    $key = (string) Str::uuid7();
    $action = new EditQuote($id, 2, Quotes::content('Oprava'));
    $first = CompanyActions::run($company, $action, $key);
    $replay = CompanyActions::run($company, $action, $key);

    expect($replay->data)->toBe($first->data)
        ->and(CompanyActions::count($company, 'quote_revisions'))->toBe(2)
        ->and(count(CompanyActions::events($company, 'quote.edited')))->toBe(1);
});

it('zastaralá editace i odeslání skončí konfliktem bez změny obsahu', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    CompanyActions::run($company, new EditQuote($id, 1, Quotes::content('Aktuální')));
    $edit = CompanyActions::run($company, new EditQuote($id, 1, Quotes::content('Zastaralá')));
    $send = Quotes::run($company, new SendQuote($id, 1));

    expect($edit->outcome)->toBe(Outcome::Conflict)->and($send->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::revision($company, $id)->sent_at)->toBeNull()
        ->and(Quotes::lines($company, $id)[0]['name'])->toBe('Aktuální');
});

it('schválenou nabídku nelze přepsat, vícepráce jsou další nabídka stejné zakázky', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    CompanyActions::run($company, new RunStatement('update quotes set state = ? where id = ?', [Quote::ACCEPTED, $id]));
    $edit = CompanyActions::run($company, new EditQuote($id, 2, Quotes::content('Vícepráce')));
    $next = CompanyActions::run($company, new CreateQuote(Quotes::load($company, $id)->job_id, Quotes::content('Vícepráce')));

    expect($edit->data['code'])->toBe('quote_closed')->and($next->ok())->toBeTrue()
        ->and($next->data['quote_id'])->not->toBe($id)
        ->and(CompanyActions::count($company, 'quotes'))->toBe(2);
});

it('události nabídky mají vazbu na zakázku a nenesou její obsah', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    CompanyActions::run($company, new EditQuote($id, 2, Quotes::content('Jan Novák 777123456')));
    $events = CompanyActions::events($company, 'quote.');

    expect(array_column($events, 'type'))->toBe(['quote.created', 'quote.sent', 'quote.edited'])
        ->and($events)->toContainNoPersonalData(['Jan Novák', '777123456']);
    foreach ([new QuoteCreated, new QuoteEdited, new QuoteSent] as $event) {
        expect(ForbiddenFields::in($event))->toBe([]);
    }
    expect(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'like', 'quote.%')->pluck('job_id')->unique()->all()))
        ->toBe([Quotes::load($company, $id)->job_id]);
});

it('ukládá součty a snapshoty sazeb přes schválené golden fixtures', function (string $fixture) {
    $data = json_decode(file_get_contents(__DIR__.'/../../Fixtures/DocumentTotals/'.$fixture.'.json'), true, flags: JSON_THROW_ON_ERROR);
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $result = CompanyActions::run($company, new CreateQuote($job, Quotes::fixture($data['input'])));
    $id = $result->data['quote_id'];

    expect(Quotes::revision($company, $id)->totals)->toEqual($data['expected']);
    foreach (Quotes::lines($company, $id) as $index => $line) {
        expect($line['vat_rate_bp'])->toBe($data['expected']['lines'][$index]['vat_rate_bp'])
            ->and($line['currency'])->toBe('CZK')->and($line['origin'])->toBe('said');
    }
})->with(['non-payer', 'payer-net', 'payer-gross', 'reverse-charge-92e', 'credit-note', 'cash', 'rate-change-before', 'rate-change-after']);

it('neplatná editace zachová koncept i odeslanou historii beze změny', function (bool $sent, Closure $content, string $code) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    if ($sent) {
        Quotes::run($company, new SendQuote($id, 1));
    }
    $before = Quotes::revision($company, $id)->toArray();
    $lines = Quotes::lines($company, $id);
    $version = Quotes::load($company, $id)->version;
    $result = CompanyActions::run($company, new EditQuote($id, $version, $content()));
    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe($code)
        ->and(Quotes::revision($company, $id)->toArray())->toBe($before)
        ->and(Quotes::lines($company, $id))->toBe($lines)
        ->and(Quotes::load($company, $id)->version)->toBe($version)
        ->and(CompanyActions::count($company, 'quote_revisions'))->toBe(1);
})->with([false, true])->with([
    'prázdné položky' => [fn () => new QuoteContent([], 'net', '2026-11-05'), 'quote_lines_required'],
    'neplatné datum' => [fn () => new QuoteContent(Quotes::content()->lines, 'net', '2026-02-30'), 'invalid_quote_date'],
    'neplatná platnost' => [fn () => new QuoteContent(Quotes::content()->lines, 'net', '2026-11-05', '2026-02-30'), 'invalid_quote_date'],
    'neznámý základ ceny' => [fn () => new QuoteContent(Quotes::content()->lines, 'unknown', '2026-11-05'), 'invalid_price_basis'],
    'chybějící název' => [fn () => Quotes::content(' '), 'invalid_quote_line'],
    // Pevná mez, ne konstanta: musí sedět s CHECKem `quote_lines_name_check`.
    'název nad 500 znaků' => [fn () => Quotes::content(str_repeat('a', 501)), 'invalid_quote_line'],
    'neznámý původ' => [fn () => new QuoteContent([
        new QuoteLine('Práce', '20', Unit::SquareMetre, 35000, 'non_payer', null, 'unknown'),
    ], 'net', '2026-11-05'), 'invalid_quote_line'],
    'neznámý režim DPH' => [fn () => new QuoteContent([
        new QuoteLine('Práce', '20', Unit::SquareMetre, 35000, 'unknown', null, 'said'),
    ], 'net', '2026-11-05'), 'invalid_vat_mode'],
    'neplatné množství' => [fn () => new QuoteContent([
        new QuoteLine('Práce', 'dvacet', Unit::SquareMetre, 35000, 'non_payer', null, 'said'),
    ], 'net', '2026-11-05'), 'invalid_quantity'],
]);

it('název o 500 znacích projde kódem i CHECKem databáze', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);

    expect(CompanyActions::run($company, new EditQuote($id, 1, Quotes::content(str_repeat('a', 500))))->ok())->toBeTrue()
        ->and(mb_strlen(Quotes::lines($company, $id)[0]['name']))->toBe(500);
});

it('každá položka dostane sazbu své pozice ve výpočtu, i když se sazby liší', function () {
    $data = json_decode(file_get_contents(__DIR__.'/../../Fixtures/DocumentTotals/payer-net.json'), true, flags: JSON_THROW_ON_ERROR);
    $line = $data['input']['lines'][0];
    $data['input']['lines'] = [
        ['description' => 'Lepidlo', 'vat_mode' => 'standard', 'vat_code' => 'reduced'] + $line,
        ['description' => 'Pokládka vinylu'] + $line,
    ];
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $id = CompanyActions::run($company, new CreateQuote($job, Quotes::fixture($data['input'])))->data['quote_id'];

    expect(array_map(fn (array $row) => [$row['position'], $row['name'], $row['vat_code'], $row['vat_rate_bp']], Quotes::lines($company, $id)))
        ->toBe([[1, 'Lepidlo', 'reduced', 1200], [2, 'Pokládka vinylu', 'standard', 2100]])
        ->and(array_column(Quotes::revision($company, $id)->totals['lines'], 'vat_rate_bp'))->toBe([1200, 2100]);
});
