<?php

use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

/*
 * Dvě rozpracované faktury z téže nabídky vystavené souběžně (#2563): slevu v korunách z celé nabídky dostane jen jedna.
 * Třetí spojení drží zámek nabídky, dokud na něj obě vystavení nečekají.
 */
const DISCOUNT_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'invoice_discount_race'");
    $company = Tests\Support\Companies::find($argv[1]);
    $result = Tests\Support\Documents\Issuing::run($company, Tests\Support\Documents\Issuing::action($company, $argv[2]));
    echo $result->ok() ? 'ok' : $result->reason;
    PHP;

it('dvě souběžná vystavení z téže nabídky: slevu v korunách nese jedna faktura, druhá se nevystaví', function () {
    $company = DiscountedInvoices::company(false);
    $content = Quotes::content()->withDiscounts([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content);
    $drafts = [DiscountedInvoices::draft($company, $quote), DiscountedInvoices::draft($company, $quote)];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key(DiscountsLeft::LOCK, $quote)]);
        foreach ($drafts as $draft) {
            $processes[] = AppProcess::start(DISCOUNT_RACE_SCRIPT, [$company->id, $draft]);
        }
        AppProcess::waitUntilBlocked('invoice_discount_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $said = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $said[] = $process->getOutput();
    }
    sort($said);

    expect($said)->toBe(['Sleva 500 Kč už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám.', 'ok']);
});
