<?php

use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

uses(CleanDatabase::class);

/*
 * Dvě souběžné ruční platby na tentýž doklad nepřekročí jeho částku (#52, review #1410 S2). Každý proces zapíše
 * platbu skutečnou akcí `RecordManualPayment` za vlastníka. Druhé spojení drží zámek dokladu, dokud na něj oba
 * procesy nečekají; pak projde jen jedna platba celého zbytku a druhá dostane „nic k úhradě“.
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

/**
 * @return list<string> výsledky obou plateb
 */
function raceForPayment(string $companyId, string $ownerId, string $documentId, ?int $amount): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from documents where id = ? for update', [$documentId]);
        foreach ([1, 2] as $_) {
            $processes[] = AppProcess::start(PAYMENT_RACE_SCRIPT, [$companyId, $ownerId, $documentId, $amount === null ? '' : (string) $amount]);
        }
        AppProcess::waitUntilBlocked('payment_race', 2, $processes);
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

    $results = raceForPayment($company->id, $owner->id, $document, $amount);

    $allocated = CompanyContext::run($company->id, fn () => array_map(intval(...), DB::table('payment_allocations')->where('document_id', $document)->pluck('amount')->all()));
    expect($results)->toBe($expected)
        ->and(array_sum($allocated))->toBeLessThanOrEqual(237500)
        ->and(CompanyActions::count($company, 'payments'))->toBe(count($allocated));
})->with([
    'obě celý zbytek („zaplatil“)' => [null, ['nothing_to_pay', 'ok']],
    'obě 2 000 z 2 375' => [200000, ['allocation_exceeds_document', 'ok']],
]);
