<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Proposals\PersonErasure\CardContentErasure;

/**
 * Důvod opravy dobropisu mimo doklad (#297, ADR 0040): je to volný text řemeslníka a může nést osobní údaj zákazníka. Na
 * vystaveném dokladu zůstává (§ 35 ZDPH), z karty a ze vstupů příkazů mizí. U zákazníka vymazaného až po vystavení to
 * udělají kroky výmazu ({@see DocumentsErasureStep}, krok návrhů); dobropis vystavený až po výmazu už žádný krok neprojde
 * (opakovaný výmaz nic nedělá), proto totéž udělá vystavení samo ({@see self::forgetIssued()}).
 */
final readonly class CorrectionReasons
{
    public function __construct(private CardContentErasure $cards) {}

    /**
     * Po vystavení dobropisu `$credit`, v téže transakci: je-li jeho zákazník vymazaný, vyprázdní karty dobropisu a důvod
     * ve vstupech příkazů, i v tom, který právě běží. Volající drží zámek zákazníka, takže souběžný výmaz buď proběhl
     * a je tu vidět, nebo počká a vystavení najde.
     *
     * @throws Rejection
     */
    public function forgetIssued(ActionContext $context, Document $credit): void
    {
        if (! ErasedCustomerDocuments::includes($credit)) {
            return;
        }
        $this->cards->afterIssue($context, $credit->id);
        self::redact($context, [$credit->id]);
    }

    /**
     * Důvod opravy ve vstupech vystavení dobropisů `$documentIds`, i odmítnutých pokusů.
     *
     * @param  list<string>  $documentIds
     */
    public static function redact(ActionContext $context, array $documentIds): void
    {
        InvocationInput::redact($context, IssueCreditNote::class, ['documentId' => $documentIds]);
    }
}
