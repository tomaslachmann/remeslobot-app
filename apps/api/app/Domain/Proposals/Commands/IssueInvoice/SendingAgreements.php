<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Co na odeslání faktury, kterou parťák vystaví sám podle dohody, říkají dohody o psaní zákazníkovi (#1617). Jediné místo
 * obou pravidel; nerozhodnuté otázky zakladatele, výchozí je opatrnější varianta (parťák se zeptá):
 * - {@see self::NEVER_INITIATE}: platí „nikdy mu sama nepiš“ (i jen o penězích), karta počká na řemeslníka a zpráva
 *   zařazená před zákazem neodejde ({@see self::heldAsAssistant()}). Když zákaz fakturu držet nemá, obojí odsud zmizí.
 * - {@see self::MESSAGES_ASK}: u vlastních zpráv zákazníkovi platí „zeptej se“, karta počká. Chybějící dohoda
 *   o zprávách nic nedrží.
 *
 * Faktury, kterou řemeslník potvrdil sám, se netýkají. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class SendingAgreements
{
    public const string NEVER_INITIATE = 'never_initiate';

    public const string MESSAGES_ASK = 'messages_ask';

    public function __construct(private NeverInitiateRules $bans, private RulesInEffect $rules) {}

    /** Kód dohody, kvůli které parťák fakturu `$invoice` sám zákazníkovi poslat nesmí, nebo `null`. */
    public function holding(Document $invoice): ?string
    {
        $customer = Person::query()->with('roles')->find(PersonMerge::currentId(DocumentCustomer::of($invoice)));
        $target = RuleTarget::forCustomer($customer, $invoice->job_id);
        if ($this->bans->forbidding($target, MoneyArea::NAME) !== null) {
            return self::NEVER_INITIATE;
        }
        $messages = AreaAgreements::onTopic($this->rules->layered(AutonomyKind::NAME, $target), MessagesArea::NAME);

        return $messages !== null && ! AutonomyKind::grants(AutonomyKind::levelOf($messages->params)) ? self::MESSAGES_ASK : null;
    }

    /** Drží zprávu s fakturou z příkazu `$command` zákazy jako zprávu, kterou parťák zahajuje sám? Ano, když kartu schválila dohoda. */
    public static function heldAsAssistant(ApprovedCommand $command): bool
    {
        return Answer::byAgreement($command->answer);
    }
}
