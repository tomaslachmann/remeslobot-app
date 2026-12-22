<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleTarget;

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
    public function __construct(private NeverInitiateRules $bans) {}

    /** Zakazuje dohoda „nikdy mu sama nepiš“ parťákovi poslat fakturu `$invoice` zákazníkovi bez řemeslníka? */
    public function forbids(Document $invoice): bool
    {
        $customer = Person::query()->with('roles')->find(PersonMerge::currentId(DocumentCustomer::of($invoice)));

        return $this->bans->forbidding(RuleTarget::forCustomer($customer, $invoice->job_id), MoneyArea::NAME) !== null;
    }

    /** Drží zprávu s fakturou z příkazu `$command` zákazy jako zprávu, kterou parťák zahajuje sám? Ano, když kartu schválila dohoda. */
    public static function heldAsAssistant(ApprovedCommand $command): bool
    {
        return Answer::byAgreement($command->answer);
    }
}
