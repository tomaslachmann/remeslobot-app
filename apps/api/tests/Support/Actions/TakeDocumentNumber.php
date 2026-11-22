<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Documents\NumberSeries\NumberSeries;
use App\Domain\Documents\Types\DocumentTypes;

/**
 * Testovací akce: vezme číslo z řady jako vystavení, ale bez snapshotu (ten přidá vystavení, #48 část B).
 * S `$reject` po vzetí čísla odmítne, takže se transakce vrátí jako vystavení, které selže.
 */
final readonly class TakeDocumentNumber implements Action, Free
{
    public function __construct(public string $docType, public int $year = 2026, public bool $reject = false) {}

    public function handle(ActionContext $context): array
    {
        $taken = NumberSeries::take(app(DocumentTypes::class)->get($this->docType), $this->year);
        if ($this->reject) {
            throw new Rejection('issue_failed', 'Vystavení selhalo po vzetí čísla.');
        }

        return $taken;
    }
}
