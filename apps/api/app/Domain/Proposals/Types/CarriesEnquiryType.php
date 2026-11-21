<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, jehož karta sama řekne, poptávku které zakázky nese (CONTEXT: Karta poptávky, #1198), podle
 * uloženého obsahu: karta poptávky je oznámení s vlastní zakázkou. Karty ostatních druhů nesou poptávku zakázky
 * svého prvního termínu, stejně jako místo realizace (`job_sites`) bere výpis z termínů karty; druh s tímto
 * rozhraním rozhoduje sám, i když termín má.
 */
interface CarriesEnquiryType extends ProposalType
{
    /** Zakázka, jejíž poptávku karta `$proposal` nese, malými písmeny; `null` = karta poptávku nenese. */
    public function enquiryJob(Proposal $proposal): ?string;
}
