<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Nastavení odchozích zpráv firmy, kořen agregátu: kdy smí parťák zákazníkovi sám zahájit
 * zprávu (opak tichých hodin). Firma bez řádku má výchozí okno ({@see InitiationWindow}).
 *
 * @property string $id
 * @property array<mixed> $initiation_window
 * @property int $version
 */
final class OutboundSettings extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'outbound_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['initiation_window' => 'array', 'version' => 'integer'];
    }
}
