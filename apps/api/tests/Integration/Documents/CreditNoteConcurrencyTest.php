<?php

use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;

uses(CleanDatabase::class);

/*
 * Dva dobropisy k téže faktuře souběžně (#54): každý sám se do faktury vejde, oba spolu ne. Vystavení dobropisů
 * jedné faktury jdou za sebou, takže druhý vidí první a překročení se odmítne. Druhé spojení drží zámek faktury,
 * dokud na něj oba procesy nečekají.
 */
const CREDIT_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'credit_note_race'");
    $company = Tests\Support\Companies::find($argv[1]);
    $result = Tests\Support\Documents\CreditNotes::run($company, App\Domain\Documents\Actions\IssueCreditNote::direct($argv[2], 1, [Tests\Support\Documents\CreditNotes::amount(1, 993000)], -993000, Tests\Support\Documents\CreditNotes::REASON));
    echo $result->ok() ? 'ok' : $result->rejectionCode('none');
    PHP;

it('dva souběžné dobropisy, které spolu překročí fakturu: jeden projde, druhý je odmítnutý', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $drafts = [CreditNotes::draft($company, $invoice), CreditNotes::draft($company, $invoice)];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key(InvoiceCredits::LOCK, $invoice)]);
        foreach ($drafts as $draft) {
            $processes[] = AppProcess::start(CREDIT_RACE_SCRIPT, [$company->id, $draft]);
        }
        AppProcess::waitUntilBlocked('credit_note_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $outputs = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outputs[] = $process->getOutput();
    }

    expect($outputs)->toEqualCanonicalizing(['ok', 'credit_exceeds_invoice']);
});

it('dobropis přesměrovaný mimo aplikaci na položku jiné faktury akce nepřijme jako dřívější opravu', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $other = CreditNotes::invoice($company);
    $first = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    $owner = DB::connection(Connections::OWNER);
    $foreign = $owner->table('document_lines')->where('document_id', $other)->where('position', 2)->value('id');
    // Vlastník databáze s vypnutými triggery (neměnnost i odkaz na opravovanou fakturu), jako zásah mimo aplikaci.
    $owner->statement('alter table document_lines disable trigger user');
    try {
        $owner->update('update document_lines set corrected_line_id = ? where document_id = ?', [$foreign, $first->data['document_id']]);
    } finally {
        $owner->statement('alter table document_lines enable trigger user');
    }

    expect(fn () => CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000))->toThrow(LogicException::class, 'Položka dobropisu neodkazuje na položku faktury.');
});
