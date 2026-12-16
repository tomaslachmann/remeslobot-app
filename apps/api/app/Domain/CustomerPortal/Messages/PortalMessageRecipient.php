<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Jobs\JobCustomer;

/**
 * Komu a k čemu zpráva s odkazem do portálu jde ({@see PortalMessages}, #277 a #1530): zakázka, ke které odkaz vydá
 * {@see PortalLinks::issueLinked()} (`null` = odkaz na člověka, doklad bez zakázky, #1907), zákazník, kterému patří,
 * a záznam, se kterým zpráva odchází (doklad, nabídka, podepsaný předávací protokol), pro stopu neodeslání. Skládá ji modul, který zprávu posílá;
 * cesta zprávy se podle druhu záznamu nevětví.
 */
final readonly class PortalMessageRecipient
{
    /**
     * @param  string|null  $jobId  zakázka odkazu; `null` = odkaz na člověka bez zakázky
     * @param  string  $personId  zákazník, kterému zpráva i odkaz patří
     * @param  string  $recordId  záznam, se kterým zpráva odchází (doklad, nabídka, předávací protokol)
     */
    public function __construct(public ?string $jobId, public string $personId, public string $recordId) {}

    /** Zákazník dokladu ({@see DocumentCustomer}) a odkaz podle vlastníka dokladu. Čte ve firmě z kontextu volajícího. */
    public static function ofDocument(Document $document): self
    {
        return new self($document->job_id, DocumentCustomer::of($document), $document->id);
    }

    /**
     * Zákazník zakázky `$jobId` ({@see JobCustomer}) a odkaz její zakázky, pro záznam zakázky `$recordId` (nabídka,
     * podepsaný předávací protokol). Čte ve firmě z kontextu volajícího.
     */
    public static function ofJob(string $jobId, string $recordId): self
    {
        return new self($jobId, JobCustomer::of($jobId), $recordId);
    }
}
