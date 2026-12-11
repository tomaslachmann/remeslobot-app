<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\JobCustomer;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Actions\InsideAction;
use Tests\Support\AppProcess;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;

uses(CleanDatabase::class);

/*
 * Zámky faktury přiřazené k zakázce na odkazu na člověka (#1918, review #1928 L2 a L3): přiřazení a vydání odkazu na
 * člověka jdou za sebou pod zámkem člověka, „otevřel“ na stránce zakázky i na odkazu na člověka pod zámkem zákazníka.
 * Zámek drží test spojením vlastníka, akce běží v podprocesu.
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['company' => $companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

/**
 * Faktura bez zakázky na zákazníka, jehož zakázka `job` vznikla s ní.
 *
 * @return array{customer: string, job: string, invoice: string}
 */
function assignedLocksScene(Company $company): array
{
    $invoice = CreditNotes::invoice($company);
    $job = (string) DocumentDrafts::load($company, $invoice)->job_id;
    $customer = CompanyContext::run($company->id, fn () => JobCustomer::of($job));
    PersonDocuments::move($company, $invoice, $customer);

    return ['customer' => $customer, 'job' => $job, 'invoice' => $invoice];
}

function assignedLocksLink(Company $company, string $personId): string
{
    $id = (string) Str::uuid7();
    InsideAction::run($company->id, fn () => PortalLink::query()->create(['id' => $id, 'job_id' => null, 'person_id' => $personId, 'token_hash' => hash('sha256', $id)]));

    return $id;
}

/**
 * Drží zámek `$scope`/`$key` spojením vlastníka, dokud `$meanwhile` neskončí; procesy z `$start` na něj musí čekat.
 *
 * @param  Closure(): list<Process>  $start
 * @return list<Process>
 */
function assignedLocksHeld(string $scope, string $key, string $applicationName, Closure $start, ?Closure $meanwhile = null): array
{
    $owner = DB::connection(Connections::OWNER);
    $lock = TransactionLock::key($scope, $key);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    try {
        $processes = $start();
        AppProcess::waitUntilBlocked($applicationName, count($processes), $processes);
        $meanwhile?->__invoke();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))->and(trim($process->getOutput()))->toBe('ok');
    }

    return $processes;
}

it('přiřazení čeká na zámek člověka a doklad si zapamatuje i odkaz vydaný mezitím', function () {
    $scene = assignedLocksScene($this->company);
    $link = null;

    assignedLocksHeld('portal_link_person', "{$this->company->id}:{$scene['customer']}", 'assign_person_lock_test', fn () => [AppProcess::start(<<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'assign_person_lock_test'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Documents\Actions\AssignDocumentToJob($argv[2], $argv[3]), 'test-assign-lock');
        echo $result->ok() ? 'ok' : $result->rejectionCode('none');
        PHP, [$this->company->id, $scene['invoice'], $scene['job']])], function () use (&$link, $scene) {
        $link = assignedLocksLink($this->company, $scene['customer']);
    });

    expect(CompanyContext::run($this->company->id, fn () => DB::table('portal_link_documents')->where('portal_link_id', $link)->pluck('document_id')->all()))
        ->toBe([$scene['invoice']]);
});

it('vydání odkazu na člověka čeká na týž zámek člověka', function () {
    $scene = assignedLocksScene($this->company);

    assignedLocksHeld('portal_link_person', "{$this->company->id}:{$scene['customer']}", 'issue_person_lock_test', fn () => [AppProcess::start(<<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'issue_person_lock_test'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\CustomerPortal\Internal\Actions\IssuePortalLink((string) Illuminate\Support\Str::uuid7(), null, $argv[3], hash('sha256', 'zamek')), 'test-issue-lock');
        echo $result->ok() ? 'ok' : $result->rejectionCode('none');
        PHP, [$this->company->id, $this->user->id, $scene['customer']])]);
});

it('otevření stránky zakázky a odkazu na člověka čeká na zámek zákazníka a „otevřel“ zapíše jednou', function () {
    $scene = assignedLocksScene($this->company);
    $person = assignedLocksLink($this->company, $scene['customer']);
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'opening_customer_lock_test'");
        $link = App\Support\Tenancy\CompanyContext::run($argv[1], fn () => App\Domain\CustomerPortal\PortalLink::query()->findOrFail($argv[2]));
        app(App\Domain\CustomerPortal\Openings\PortalOpenings::class)->record($link);
        echo 'ok';
        PHP;
    $assign = CompanyActions::run($this->company, new AssignDocumentToJob($scene['invoice'], $scene['job']));
    expect($assign->ok())->toBeTrue((string) $assign->reason);
    $jobLink = app(PortalLinks::class)->open(app(PortalLinks::class)->issue(Actor::tradesman($this->company->id, $this->user->id), $scene['job'], $scene['customer']));

    assignedLocksHeld('portal_opening', "{$this->company->id}:{$scene['customer']}", 'opening_customer_lock_test', fn () => [
        AppProcess::start($script, [$this->company->id, $person]),
        AppProcess::start($script, [$this->company->id, (string) $jobLink?->id]),
    ]);

    expect(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.opened')->where('aggregate_id', $scene['invoice'])->count()))->toBe(1);
});
