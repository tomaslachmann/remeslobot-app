<?php

namespace App\Domain\Ai\Internal;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Záznam jednoho volání modelu. Obsahuje vstup a výstup, tedy i osobní údaje, proto má krátkou
 * retenci (`retain_until`, ADR 0040) a maže se plánovaným `model:prune`.
 *
 * Technický log, ne doménový model (ADR 0035): nepoužívá `BelongsToCompany`, firmu bere
 * z kontextu při zápisu a čtení hlídá RLS (`CompanyTable::enableLogRls`).
 *
 * @property string $id
 * @property string|null $company_id
 * @property string $purpose
 * @property string $provider
 * @property string $model
 * @property string $status
 * @property string|null $stop_reason
 * @property array<string, mixed> $request
 * @property array<string, mixed>|null $response
 * @property string|null $error
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int|null $cost_microusd
 * @property int $latency_ms
 * @property int|null $first_text_ms
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $retain_until
 */
final class ModelCall extends Model
{
    use HasUuids, MassPrunable;

    public const UPDATED_AT = null;

    protected $connection = 'pgsql_log';

    protected $table = 'model_calls';

    protected $guarded = [];

    /**
     * Maže retenční role: aplikace záznamy jiných firem nevidí a mazat nesmí žádné.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on('pgsql_retention')->where('retain_until', '<=', now());
    }

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'response' => 'array',
            'retain_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
