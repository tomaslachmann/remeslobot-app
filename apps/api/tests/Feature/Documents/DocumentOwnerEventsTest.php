<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Models\User;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;

/*
 * Události dokladu nesou vlastníka dokladu: zakázku, nebo bez ní člověka (#1893, story #1659). Koncept na člověka
 * zatím žádná akce nezaloží (#1885), proto ho test přepne na člověka přímo v databázi.
 */

/** Koncept faktury přepnutý ze zakázky na nového člověka; vrací [ID dokladu, ID člověka]. */
function ownerEventsPersonDraft(Company $company): array
{
    $id = DocumentDrafts::create($company);
    $person = People::create($company, 'Petr Svoboda', '777200300');
    CompanyActions::run($company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $id]));

    return [$id, $person];
}

/** Vystaví doklad, zapíše na něj ruční platbu a stornuje ji; vrací ID platby. */
function ownerEventsPayAndReverse(Company $company, User $owner, string $id): string
{
    CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: 100000));
    $actor = Actor::tradesman($company->id, $owner->id);
    $paid = CompanyActions::run($company, new RecordManualPayment($id, null, null), actor: $actor);
    $payment = CompanyActions::string($paid->data['payment_id'] ?? null, 'Platba nevznikla: '.$paid->reason);
    CompanyActions::run($company, new ReversePayment($payment), actor: $actor);

    return $payment;
}

/** @return array{Company, User} */
function ownerEventsCompany(): array
{
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);

    return [$company, $owner];
}

it('události dokladu na člověka nesou člověka a prázdnou zakázku', function () {
    [$company, $owner] = ownerEventsCompany();
    [$id, $person] = ownerEventsPersonDraft($company);
    $payment = ownerEventsPayAndReverse($company, $owner, $id);
    $owned = ['job_id' => null, 'person_id' => $person];

    expect(CompanyActions::events($company, 'document.issued')[0]['payload'])->toMatchArray([...$owned, 'doc_type' => InvoiceType::NAME])
        ->and(CompanyActions::events($company, 'payment.'))->toEqual([
            ['type' => 'payment.recorded', 'aggregate_id' => $payment, 'payload' => [...$owned, 'document_id' => $id, 'source' => 'manual']],
            ['type' => 'payment.reversed', 'aggregate_id' => $payment, 'payload' => [...$owned, 'document_id' => $id]],
        ]);
});

it('smazaný koncept na člověka nese v události člověka', function () {
    [$company] = ownerEventsCompany();
    [$id, $person] = ownerEventsPersonDraft($company);

    CompanyActions::run($company, new DeleteDocumentDraft($id, 1));

    expect(CompanyActions::events($company, 'document.draft_deleted')[0]['payload'])
        ->toEqual(['job_id' => null, 'person_id' => $person, 'doc_type' => InvoiceType::NAME]);
});

it('události dokladu se zakázkou nesou zakázku a prázdného člověka', function () {
    [$company, $owner] = ownerEventsCompany();
    $id = DocumentDrafts::create($company);
    $job = DocumentDrafts::load($company, $id)->job_id;
    $payment = ownerEventsPayAndReverse($company, $owner, $id);
    $owned = ['job_id' => $job, 'person_id' => null];

    expect(CompanyActions::events($company, 'document.draft_created')[0]['payload'])->toEqual([...$owned, 'doc_type' => InvoiceType::NAME])
        ->and(CompanyActions::events($company, 'payment.'))->toEqual([
            ['type' => 'payment.recorded', 'aggregate_id' => $payment, 'payload' => [...$owned, 'document_id' => $id, 'source' => 'manual']],
            ['type' => 'payment.reversed', 'aggregate_id' => $payment, 'payload' => [...$owned, 'document_id' => $id]],
        ]);
});
