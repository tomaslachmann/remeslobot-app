<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;

/**
 * Co na odeslání faktury, kterou parťák vystaví sám podle dohody, říkají dohody o psaní zákazníkovi (#1617). Jediné místo
 * toho pravidla (zakladatel 22. 12. 2026):
 * - „nikdy mu sama nepiš“ (i jen o penězích): „Počkat na mě (Doporučeno)“. Karta počká na řemeslníka ({@see self::forbids()})
 *   a zpráva zařazená před zákazem neodejde ({@see self::heldAsAssistant()});
 * - „na zprávy se mě nejdřív zeptej“: „Poslat hned (Doporučeno)“. Dohoda o fakturách odeslání zahrnuje, úroveň
 *   samostatnosti ve zprávách se proto nečte.
 *
 * Faktury, kterou řemeslník potvrdil sám, se netýkají. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class SendingAgreements
{
    public function __construct(private Authorization $agreements) {}

    /**
     * Zakazuje dohoda „nikdy mu sama nepiš“ parťákovi poslat fakturu `$invoice` zákazníkovi bez řemeslníka? Rozhodují
     * dohody na jednom místě ({@see Authorization}) o zprávě o penězích, kterou parťák zahajuje sám, se zakázkou faktury.
     */
    public function forbids(Document $invoice): bool
    {
        $act = Act::initiatedMessage(null, MoneyArea::NAME, true, PersonMerge::currentId(DocumentCustomer::of($invoice)), jobId: $invoice->job_id);

        return $this->agreements->decide($act)->denial() !== null;
    }

    /** Drží zprávu s fakturou z příkazu `$command` zákazy jako zprávu, kterou parťák zahajuje sám? Ano, když kartu schválila dohoda. */
    public static function heldAsAssistant(ApprovedCommand $command): bool
    {
        return Answer::byAgreement($command->answer);
    }
}
