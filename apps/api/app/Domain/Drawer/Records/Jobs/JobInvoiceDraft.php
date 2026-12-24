<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Company\CompanyRoles;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;

/**
 * Čekající koncept faktury zakázky ve čtení zakázky (#1465, živá zkouška 27): koncept není vystavená faktura, druh
 * `invoices` ho nevypíše, a Bára by koncept založený mimo rozhovor (nebo dávno mimo okno paměti nástrojů) neviděla
 * a nový seznam položek by ho přepsal. Tentýž koncept, který použije `propose_invoice` ({@see InvoiceJob::draft()}),
 * v tvaru jeho výsledku ({@see InvoiceDraftFacts::data()}): `invoice_id`, verze a položky, odkud jsou. Peníze vidí jen
 * vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“); jinému čtenáři (Hlídač bez uživatele) pole chybí.
 * Aplikace ho nekreslí (zdroj zakázky v API ho nepřebírá). Volá se ve firmě zakázky. Koncept u zakázky vymazaného
 * zákazníka pole nenese: vystavit ho už nejde a Bára jeho doklady sama nečte (#297).
 */
final class JobInvoiceDraft
{
    /** @return array{invoice_draft?: array{invoice_id: string, version: int, lines: list<array<string, mixed>>}} */
    public static function of(Job $job, Actor $actor): array
    {
        $draft = CompanyRoles::ownerActs($actor) && ! JobCustomer::erased($job->id) ? InvoiceJob::draft($job) : null;

        return $draft === null ? [] : ['invoice_draft' => InvoiceDraftFacts::data($draft)];
    }
}
