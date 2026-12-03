<?php

namespace App\Domain\Rooms\Deliveries;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Evidence doručení webhooků poskytovatelů (CONTEXT: Evidence doručení, #241): zpráva poskytovatele patří
 * firmě, která ji dostala poprvé. Zopakovaný webhook tak po změně přidělení čísla nedojde do druhé firmy.
 * Evidence je mimo RLS a bez osobních údajů (jen poskytovatel, jeho ID zprávy a firma); aplikace ji čte
 * a zapisuje jen úzkou funkcí `inbound_delivery_company`. Společná pro kanály (SMS #241, e-mail #242).
 *
 * Retence (ADR 0040): řádek stačí po dobu, kdy poskytovatel webhook opakuje; starší maže každou hodinu
 * `model:prune` pod retenční rolí. Zaniká i s firmou.
 *
 * @property string $provider
 * @property string $provider_message_id
 * @property string $company_id
 */
final class InboundDelivery extends Model
{
    use MassPrunable;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'inbound_deliveries';

    /**
     * Firma, které zpráva patří: zapsaná dřív, jinak `$candidate`, který se tím zapíše.
     * `null`, když zprávu žádná firma nedostala a kandidát není.
     */
    public static function companyFor(string $provider, string $providerMessageId, ?string $candidate): ?string
    {
        $company = DB::scalar('select public.inbound_delivery_company(?, ?, ?)', [$provider, $providerMessageId, $candidate]);

        return is_string($company) ? $company : null;
    }

    /**
     * Maže retenční role: aplikace evidenci nevidí a mazat ji nesmí. Čas určuje databáze.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on(Connections::RETENTION)
            ->whereRaw('created_at <= now() - make_interval(hours => ?)', [Config::integer('vonage.inbound_delivery_retention_hours')]);
    }
}
