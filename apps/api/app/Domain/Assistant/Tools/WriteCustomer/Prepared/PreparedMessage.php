<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Prepared;

use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\InitiatedMessage\Writing\BanRelease;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Assistant\Tools\WriteCustomer\Times\MessageTimes;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;

/**
 * Nová zpráva z volání `write_customer`, které smí ke kontrole ({@see WriteCustomerTool}): komu jde, co k ní kontrola dostane,
 * jestli potřebuje souhlas řemeslníka ({@see CustomerWriting::needsApproval()}), co k tomu karta řekne o dohodách
 * (`$note`, {@see OwnTextCardNote}), dokument, časy, které do textu vypíše kód, a zákaz, který smí řemeslník pro tuhle
 * zprávu pustit (`$release`, {@see CustomerWriting::release()}).
 *
 * @phpstan-import-type Target from CustomerWriting
 */
final readonly class PreparedMessage
{
    /**
     * @param  Target  $target
     */
    public function __construct(public array $target, public CheckedTextScope $scope, public bool $approval, public ?PaperAttachment $paper, private ?MessageTimes $times, public string $note = '', public ?BanRelease $release = null) {}

    /** Návrh s vypsanými časy ({@see MessageTimes::fill()}); text nad stropem brány zůstává nedoplněný, neodejde. */
    public function filled(Draft $draft): Draft|Malformed
    {
        return $this->times === null || $draft->aboveGate ? $draft : $this->times->fill($draft);
    }

    /** Nález kontroly slovy hotové zprávy ({@see MessageTimes::shown()}). */
    public function shown(?CheckVerdict $found): ?CheckVerdict
    {
        return $found === null || $this->times === null ? $found : $this->times->shown($found);
    }
}
