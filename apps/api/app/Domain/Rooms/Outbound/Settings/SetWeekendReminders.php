<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rooms\Outbound\HeldMessages;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rules\WeekendReminderAgreement;

/**
 * Řemeslník odpověděl, jestli jeho výslovný zákaz víkendu v okně zpráv platí i pro připomínky
 * termínů ({@see WeekendWindow}); stejné pravidlo platí i pro potvrzení termínu zákazníkovi (#673). Odpověď je dohoda firmy
 * {@see WeekendReminderAgreement} (zakladatel 3. 11. 2026: „privilegia davame vpodstate na vse“; #1619). Zapisuje ji jen řemeslník,
 * stejně jako okno.
 * S „smí“ se zruší zdržení čekajícím zprávám s víkendovým oknem, takže připomínka, kvůli které se
 * Bára ptala, odejde ještě ve své platnosti (zakladatel: „Hned při zdržení (Doporučeno)“).
 */
final readonly class SetWeekendReminders implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(public bool $allowed) {}

    public function handle(ActionContext $context): array
    {
        $agreed = app(WeekendReminderAgreement::class)->answer($context, $this->allowed);

        return $agreed + ['released' => $this->allowed ? HeldMessages::release($context, WeekendWindow::NAME) : []];
    }
}
