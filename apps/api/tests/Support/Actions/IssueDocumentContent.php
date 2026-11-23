<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use Carbon\CarbonImmutable;
use Tests\Support\Documents\DocumentDrafts;

/**
 * Testovací akce: vystaví koncept skutečným vystavením (`Issuance`) s pevným obsahem, bez diktátu a podpisu.
 * Vystaví i typ, který akce `IssueDocument` nevystavuje (dobropis). S `$reject` po vystavení odmítne, takže se
 * transakce vrátí jako vystavení, které selže po vzetí čísla. S `$content` vystaví tento obsah místo výchozího.
 */
final readonly class IssueDocumentContent implements Action, Free
{
    public function __construct(public string $documentId, public bool $reject = false, public string $vatMode = 'non_payer', public ?int $lumpSum = null, public ?DocumentContent $content = null) {}

    public function handle(ActionContext $context): array
    {
        $result = Issuance::issue($context, LockedAggregate::find(Document::class, $this->documentId), $this->content ?? DocumentDrafts::content($this->vatMode, $this->lumpSum), CarbonImmutable::instance(now())->startOfSecond());
        if ($this->reject) {
            throw new Rejection('issue_failed', 'Vystavení selhalo po vzetí čísla.');
        }

        return $result;
    }
}
