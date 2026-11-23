<?php

use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

uses(CleanDatabase::class);

/*
 * Dvě souběžné ruční platby na tentýž doklad nepřekročí jeho částku (#52, review #1410 S2). Každý proces zapíše
 * platbu skutečnou akcí `RecordManualPayment` za vlastníka. Druhé spojení drží zámek dokladu, dokud na něj oba
 * procesy nečekají; pak projde jen jedna platba celého zbytku a druhá dostane „nic k úhradě“. Alokace mimo akci
 * (budoucí párování z banky) hlídá zámek dokladu v triggeru: druhá dostane `allocations_exceed_document` (review L2).
 */
const PAYMENT_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'payment_race'");
    $company = Tests\Support\Companies::find($argv[1]);
    $amount = $argv[4] === '' ? null : (int) $argv[4];
    try {
        $result = Tests\Support\CompanyActions::run($company, new App\Domain\Documents\Actions\RecordManualPayment($argv[3], $amount), actor: App\Domain\Actions\Actor::tradesman($company->id, $argv[2]));
        echo $result->ok() ? 'ok' : $result->rejectionCode('rejected');
    } catch (Illuminate\Database\QueryException $exception) {
        echo 'database: '.$exception->getMessage();
    }
    PHP;

/** Alokace vložená přímo příkazem SQL, bez akce a jejího zámku dokladu: hlídá ji jen trigger. */
const ALLOCATION_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'payment_race'");
    $company = Tests\Support\Companies::find($argv[1]);
    try {
        Tests\Support\CompanyActions::run($company, new Tests\Support\Actions\RunStatement(
            'insert into payment_allocations (id, company_id, payment_id, document_id, amount, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())',
            [(string) Illuminate\Support\Str::uuid7(), $company->id, $argv[2], $argv[3], (int) $argv[4]],
        ));
        echo 'ok';
    } catch (Illuminate\Database\QueryException $exception) {
        echo str_contains($exception->getMessage(), 'allocations_exceed_document') ? 'allocations_exceed_document' : 'database: '.$exception->getMessage();
    }
    PHP;

/**
 * @param  list<list<string>>  $runs  argumenty skriptu pro každý proces
 * @return list<string> výsledky procesů
 */
function raceForDocument(string $script, string $documentId, array $runs): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from documents where id = ? for update', [$documentId]);
        foreach ($runs as $args) {
            $processes[] = AppProcess::start($script, $args);
        }
        AppProcess::waitUntilBlocked('payment_race', count($runs), $processes);
    } finally {
        $owner->rollBack();
    }
    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $results[] = $process->getOutput();
    }
    sort($results);

    return $results;
}

it('dvě souběžné platby na tentýž doklad nepřekročí jeho částku', function (?int $amount, array $expected) {
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $document = DocumentDrafts::create($company);
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));

    $args = [$company->id, $owner->id, $document, $amount === null ? '' : (string) $amount];
    $results = raceForDocument(PAYMENT_RACE_SCRIPT, $document, [$args, $args]);

    $allocated = CompanyContext::run($company->id, fn () => array_map(intval(...), DB::table('payment_allocations')->where('document_id', $document)->pluck('amount')->all()));
    expect($results)->toBe($expected)
        ->and(array_sum($allocated))->toBeLessThanOrEqual(237500)
        ->and(CompanyActions::count($company, 'payments'))->toBe(count($allocated));
})->with([
    'obě celý zbytek („zaplatil“)' => [null, ['nothing_to_pay', 'ok']],
    'obě 2 000 z 2 375' => [200000, ['allocation_exceeds_document', 'ok']],
]);

it('dvě souběžné alokace mimo akci na tentýž doklad nepřekročí jeho částku: hlídá je zámek dokladu v triggeru', function () {
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $document = DocumentDrafts::create($company);
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));
    $payments = array_map(function () use ($company, $owner) {
        $id = (string) Str::uuid7();
        CompanyActions::run($company, new RunStatement(
            "insert into payments (id, company_id, source, amount, currency, paid_on, told_by, told_at) values (?, ?, 'manual', 200000, 'CZK', current_date, ?, now())",
            [$id, $company->id, $owner->id],
        ));

        return $id;
    }, [1, 2]);

    $results = raceForDocument(ALLOCATION_RACE_SCRIPT, $document, array_map(fn (string $payment) => [$company->id, $payment, $document, '200000'], $payments));

    expect($results)->toBe(['allocations_exceed_document', 'ok'])
        ->and(CompanyActions::count($company, 'payment_allocations'))->toBe(1);
});
