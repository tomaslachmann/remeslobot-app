<?php

use App\Domain\Actions\Outcome;
use App\Domain\Documents\Internal\NumberSeries;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

uses(CleanDatabase::class);

/*
 * Dvě vystavení v téže řadě souběžně dostanou dvě různá po sobě jdoucí čísla (tabulka testů #48). Každý proces
 * vystavuje vlastní koncept skutečnou akcí `IssueDocument` z vlastního diktátu. Druhé spojení drží zámek, dokud
 * na něj oba procesy nečekají.
 */
const NUMBER_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'number_series_race'");
    $company = Tests\Support\Companies::find($argv[1]);
    $result = Tests\Support\Documents\Issuing::run($company, Tests\Support\Documents\Issuing::input($company, $argv[2], $argv[3], [], 280000));
    echo $result->ok() ? $result->data['number'] : $result->outcome->value.' '.$result->reason;
    PHP;

/** Vystavení dobropisu skutečným `Issuance`: jiná řada téže firmy, stejný řetěz pečetí. */
const CREDIT_NOTE_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'number_series_race'");
    $result = Tests\Support\CompanyActions::run(Tests\Support\Companies::find($argv[1]), new Tests\Support\Actions\IssueDocumentContent($argv[2]));
    echo $result->ok() ? $result->data['number'] : $result->outcome->value.' '.$result->reason;
    PHP;

/**
 * Pustí dvě vystavení, počká, až obě narazí na zámek drženého `$hold`, pak zámek uvolní (rollback)
 * a vrátí čísla, která vystavení dostala.
 *
 * @param  Closure(Connection): void  $hold
 * @param  list<array{string, list<string>}>|null  $runs  skript a jeho argumenty za ID firmy; bez nich dvě faktury z diktátu
 * @return list<string>
 */
function raceForNumbers(string $companyId, Closure $hold, ?array $runs = null): array
{
    $company = Companies::find($companyId);
    $runs ??= array_map(fn () => [NUMBER_RACE_SCRIPT, [DocumentDrafts::create($company), Issuing::dictation($company, ['r1' => Issuing::freeRow()])]], [1, 2]);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $hold($owner);
        foreach ($runs as [$script, $arguments]) {
            $processes[] = AppProcess::start($script, [$companyId, ...$arguments]);
        }
        AppProcess::waitUntilBlocked('number_series_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $numbers = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $numbers[] = $process->getOutput();
    }

    return $numbers;
}

function seriesNextNumber(string $companyId): int
{
    return (int) CompanyContext::run($companyId, fn () => DB::table('number_series')->where('doc_type', InvoiceType::NAME)->value('next_no'));
}

it('dvě souběžná první vystavení v roce založí jednu řadu a dostanou čísla 1 a 2', function () {
    $company = Companies::create('Hájek');

    // Rozpracované založení téže řady jiným spojením: obě vystavení čekají na jeho výsledek.
    // Řada letošního roku firmy: vystavení bere rok ze dne vystavení v jejím pásmu.
    $numbers = raceForNumbers($company->id, fn ($owner) => $owner->insert(
        "insert into number_series (id, company_id, doc_type, year, next_no, created_at, updated_at) values (?, ?, 'invoice', ?, 1, now(), now())",
        [(string) Str::uuid7(), $company->id, $company->today()->year],
    ));

    expect($numbers)->toEqualCanonicalizing(['1', '2'])
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(1)
        ->and(seriesNextNumber($company->id))->toBe(3)
        // Obě vystavení jsou v jednom řetězu pečetí za sebou.
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull()
        ->and(CompanyContext::run($company->id, fn () => DB::table('documents')->orderBy('seal_no')->pluck('seal_no')->all()))->toBe([1, 2]);
});

it('dvě souběžná vystavení v existující řadě dostanou dvě po sobě jdoucí čísla bez mezery', function () {
    $company = Companies::create('Hájek');
    expect(DocumentDrafts::take($company))->toBe(1);

    $numbers = raceForNumbers($company->id, fn ($owner) => $owner->select(
        "select id from number_series where company_id = ? and doc_type = 'invoice' and year = ? for update",
        [$company->id, $company->today()->year],
    ));

    expect($numbers)->toEqualCanonicalizing(['2', '3'])
        ->and(seriesNextNumber($company->id))->toBe(4)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('souběžná vystavení ve dvou řadách téže firmy jdou do řetězu pečetí za sebou', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);
    $next = DocumentDrafts::create($company);

    // Řady faktur a dobropisů se navzájem nezdržují; obě vystavení čekají až na zámek řetězu pečetí firmy.
    $numbers = raceForNumbers($company->id, fn ($owner) => $owner->select(
        'select pg_advisory_xact_lock(hashtextextended(?, 0))',
        [TransactionLock::key(Seal::LOCK, $company->id)],
    ), [
        [NUMBER_RACE_SCRIPT, [$next, Issuing::dictation($company, ['r1' => Issuing::freeRow()])]],
        [CREDIT_NOTE_RACE_SCRIPT, [$creditNote]],
    ]);

    expect($numbers)->toBe(['2', '1'])
        ->and(CompanyContext::run($company->id, fn () => DB::table('documents')->orderBy('seal_no')->pluck('seal_no')->all()))->toBe([1, 2, 3])
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('dvě souběžná vystavení na mezi řady: jedno dostane 999 999, druhé řada odmítne', function () {
    $company = Companies::create('Hájek');
    DocumentDrafts::take($company);
    DocumentDrafts::moveInvoiceSeries($company, NumberSeries::MAX_NUMBER);

    $numbers = raceForNumbers($company->id, fn ($owner) => $owner->select(
        "select id from number_series where company_id = ? and doc_type = 'invoice' and year = ? for update",
        [$company->id, $company->today()->year],
    ));
    sort($numbers);

    expect($numbers[0])->toBe('999999')
        ->and($numbers[1])->toStartWith(Outcome::Rejected->value.' ')
        ->and(seriesNextNumber($company->id))->toBe(NumberSeries::MAX_NUMBER + 1)
        // Řetěz pečetí tu neověřujeme: řada skočila na mez bez dokladů, takže by hlásil chybějící čísla.
        ->and(CompanyContext::run($company->id, fn () => DB::table('documents')->whereNotNull('seal_no')->orderBy('seal_no')->pluck('seal_no')->all()))->toBe([1, 2]);
});
