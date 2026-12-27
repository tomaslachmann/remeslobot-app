<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Kinds\WeekendReminders\WeekendRemindersKind;
use App\Domain\Rules\WeekendReminderAgreement;

/**
 * Řemeslník odpověděl, jestli jeho výslovný zákaz víkendu v okně zpráv platí i pro připomínky
 * termínů; stejné pravidlo platí i pro potvrzení termínu zákazníkovi (#673). Odpověď je dohoda firmy
 * {@see WeekendReminderAgreement} (zakladatel 3. 11. 2026: „privilegia davame vpodstate na vse“; #1619). Zapisuje ji jen řemeslník,
 * stejně jako okno.
 * Zdržené zprávy nechá po změně posoudit znovu druh dohody ({@see WeekendRemindersKind::agreementChanged()}).
 */
final readonly class SetWeekendReminders implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(public bool $allowed) {}

    public function handle(ActionContext $context): array
    {
        return app(WeekendReminderAgreement::class)->answer($context, $this->allowed);
    }
}
