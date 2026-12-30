<?php

namespace App\Domain\Assistant\Tools\CreateAppointment;

use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Support\Tenancy\CompanyContext;

/**
 * Pro koho a ke které zakázce se podrží: zákazníka a zakázku určuje sdílené místo poptávky
 * ({@see EnquiryOfTurn}, #1188). Zákazník je zákazník místnosti tahu (G5, nikdy argument modelu)
 * a zakázka jedna z jeho otevřených zakázek: s `job_id: null` jeho jediná otevřená, a nemá-li
 * žádnou, nová poptávka. Místnost bez člověka skončí předáním (G5).
 *
 * Termín udělá jediný aktivní člen firmy. Ve firmě s víc členy parťák nehádá, kdo pojede: termín
 * domluví řemeslník (předání).
 * TODO(#143): kterého člena parťák v rozhovoru se zákazníkem vybere, až firma má víc členů.
 */
final readonly class HoldScene
{
    public const string NO_WORKER = 'Firma má víc členů a není jasné, kdo termín udělá. Nic se nepodrželo; termín domluví řemeslník.';

    private function __construct(
        public EnquiryOfTurn $enquiry,
        public string $workerUserId,
    ) {}

    /** Scéna podržení k zakázce `$enquiry`, nebo instruktivní důvod pro model, proč podržet nejde. */
    public static function of(ToolRun $run, EnquiryOfTurn $enquiry): self|string
    {
        $worker = CompanyContext::run($run->turn->companyId, fn () => TurnWorker::userId());

        return $worker === null ? self::NO_WORKER : new self($enquiry, $worker);
    }
}
