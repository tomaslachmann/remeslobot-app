<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Internal\RuleRecords;

/**
 * Druh, podle jehož dohody už něco čeká: po každém zápisu i ukončení jeho dohody ({@see RuleRecords}) to nechá posoudit
 * znovu (#1619). Volá se v transakci zápisu pod zámky dohody, když nový stav už platí.
 */
interface FollowsAgreementChange extends RuleKind
{
    public function agreementChanged(ActionContext $context): void;
}
