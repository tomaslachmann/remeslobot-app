<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\Kinds\WeekendReminders\WeekendRemindersKind;
use App\Support\Database\TransactionLock;

/**
 * Zámek nastavení odchozích zpráv firmy. Zápis dohody o okně ({@see InitiationWindowKind::lockBeforeAgreement()})
 * a o připomínkách o víkendu ({@see WeekendRemindersKind::lockBeforeAgreement()}) bere výhradní, zařazení a převzetí ({@see QueueMessage},
 * {@see ClaimMessage}) sdílený, než okno přečtou. Zpráva se tak nezdrží podle nastavení, které souběžná změna právě
 * přepisuje, a změna vidí všechny zprávy zdržené podle starého nastavení (review #186, kolo 6, L-2). Přiřazení
 * místnosti bere sdílený zámek před místností. Pořadí: nastavení, pak dohoda a její rozsah, pak místnost
 * a zpráva.
 */
final class OutboundSettingsLock
{
    private const string SCOPE = 'outbound_settings';

    public static function exclusive(ActionContext $context): void
    {
        TransactionLock::acquire(self::SCOPE, $context->companyId());
    }

    public static function shared(ActionContext $context): void
    {
        TransactionLock::acquireShared(self::SCOPE, $context->companyId());
    }
}
