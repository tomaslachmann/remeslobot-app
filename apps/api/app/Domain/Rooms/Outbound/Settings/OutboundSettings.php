<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Nastavení odchozích zpráv firmy, kořen agregátu: kdy smí parťák zákazníkovi sám zahájit
 * zprávu (opak tichých hodin). Firma bez řádku má výchozí okno ({@see InitiationWindow}).
 *
 * TODO(#194): `weekend_reminders` je privilegium firmy (odpověď řemeslníka „i připomínky termínů
 * smí o víkendu“). Patří do trvalého místa pro dohody a privilegia; až vznikne, přesunout ho tam
 * i s akcí `SetWeekendReminders` a čtením ve `WeekendWindow`. Moje rozhodnutí (implementace):
 * do té doby sloupec v nastavení odchozích zpráv, ke kterému privilegium patří.
 *
 * @property string $id
 * @property array<mixed> $initiation_window
 * @property bool|null $weekend_reminders smí připomínka termínu o víkendu, který řemeslník v okně zakázal; `null` = neodpověděl
 * @property int $version
 */
final class OutboundSettings extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'outbound_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['initiation_window' => 'array', 'weekend_reminders' => 'boolean', 'version' => 'integer'];
    }
}
