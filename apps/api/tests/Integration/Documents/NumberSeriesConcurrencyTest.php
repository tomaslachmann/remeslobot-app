<?php

use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Types\Invoice\InvoiceType;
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
    $result = Tests\Support\Documents\Issuing::run($company, new App\Domain\Documents\Actions\IssueDocument($argv[2], 1, $argv[3], [], 280000));
    echo $result->ok() ? $result->data['number'] : $result->outcome->value.' '.$result->reason;
    PHP;

/**
 * Pustí dvě vystavení, počká, až obě narazí na zámek drženého `$hold`, pak zámek uvolní (rollback)
 * a vrátí čísla, která vystavení dostala.
 *
 * @param  Closure(Connection): void  $hold
 * @return list<string>
 */
function raceForNumbers(string $companyId, Closure $hold): array
{
    $company = Companies::find($companyId);
    $drafts = array_map(fn () => [DocumentDrafts::create($company), Issuing::dictation($company, ['r1' => Issuing::freeRow()])], [1, 2]);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $hold($owner);
        $processes[] = AppProcess::start(NUMBER_RACE_SCRIPT, [$companyId, ...$drafts[0]]);
        $processes[] = AppProcess::start(NUMBER_RACE_SCRIPT, [$companyId, ...$drafts[1]]);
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
    $numbers = raceForNumbers($company->id, fn ($owner) => $owner->insert(
        "insert into number_series (id, company_id, doc_type, year, next_no, created_at, updated_at) values (?, ?, 'invoice', 2026, 1, now(), now())",
        [(string) Str::uuid7(), $company->id],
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
        "select id from number_series where company_id = ? and doc_type = 'invoice' and year = 2026 for update",
        [$company->id],
    ));

    expect($numbers)->toEqualCanonicalizing(['2', '3'])
        ->and(seriesNextNumber($company->id))->toBe(4)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});
