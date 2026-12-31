<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Types\Approval\Agreements\AgreementChoice;
use App\Domain\Proposals\Types\ShowsAgreements;

/**
 * Karta návrhu ve výpisu pro aplikaci: čekající návrh a zakázky, jejichž místo realizace karta
 * řemeslníkovi ukáže (#867), a poptávka, kterou karta nese (karta poptávky nebo karta termínu, #1198),
 * se zápisem poptávky: částí pro zákazníka a zápisem firmy (každý `null`, dokud nevznikl, #1580). Která to jsou, skládá {@see ProposalCards}. `recipient` je kudy a kam odejde zpráva, o které karta rozhoduje ({@see MessageRecipients}). `asksBecause` je věta, že se Bára ptá kvůli střetu dvou dohod (#2537).
 *
 * @phpstan-import-type View from AgreementChoice
 */
final readonly class ProposalCard
{
    /**
     * @param  list<Job>  $jobSites  jen zakázky s místem realizace
     * @param  View|null  $agreements  dohody, které karta navrhuje ({@see ShowsAgreements})
     */
    public function __construct(public OpenProposal $open, public array $jobSites, public ?Job $enquiry = null, public ?EnquiryBrief $brief = null, public ?EnquiryBrief $companyBrief = null, public ?MessageRecipient $recipient = null, public ?string $asksBecause = null, public ?array $agreements = null) {}
}
