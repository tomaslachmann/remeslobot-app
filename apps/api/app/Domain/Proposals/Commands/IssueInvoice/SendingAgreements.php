<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Topic;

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
    public function __construct(private Authorization $authorization) {}

    /** Zakazuje dohoda „nikdy mu sama nepiš“ parťákovi poslat fakturu `$invoice` zákazníkovi bez řemeslníka? */
    public function forbids(Document $invoice): bool
    {
        // Zákaz, který přebila přesnější dohoda, nedrží; zákaz ve střetu s jinou dohodou drží do slova řemeslníka.
        return $this->authorization->decide(self::act($invoice))->reason(Execution::Deny) !== null;
    }

    /** Odeslání faktury `$invoice` jako zpráva o penězích, kterou Bára zahajuje sama. */
    public static function act(Document $invoice): Act
    {
        $about = $invoice->job_id !== null ? Job::ref($invoice->job_id) : Person::ref(DocumentCustomer::of($invoice));
        $area = MoneyArea::NAME;

        return new Act(Effect::Outward, Initiator::Assistant, $area, [new Topic($area, trusted: true)], [new Target($about, Relation::Subject)]);
    }

    /** Drží zprávu s fakturou z příkazu `$command` zákazy jako zprávu, kterou parťák zahajuje sám? Ano, když kartu schválila dohoda. */
    public static function heldAsAssistant(ApprovedCommand $command): bool
    {
        return Answer::byAgreement($command->answer);
    }
}
