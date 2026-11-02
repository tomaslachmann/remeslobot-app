<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Prompt;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Záznam jednoho volání modelu. Obsahuje vstup a výstup, tedy i osobní údaje, proto má krátkou
 * retenci (`retain_until`, nejvýš 30 dní, ADR 0040), maže se plánovaným `model:prune` a zaniká
 * s firmou.
 *
 * Technický log, ne doménový model (ADR 0035): nepoužívá `BelongsToCompany`. Zapisuje ho jen
 * {@see self::record()} vlastním spojením; čte se přes hlavní spojení, kde ho hlídá RLS
 * (`CompanyTable::enableLogRls`), tedy v `CompanyContext::run()`.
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

    /** Účel volání, které smí běžet bez firmy (eval sada). */
    public const string EVAL = 'eval';

    public const UPDATED_AT = null;

    protected $table = 'model_calls';

    protected $guarded = [];

    /**
     * Firma, za kterou se volání zaznamená: firma ze `CompanyContext::scope()`. Bez firmy
     * smí jen eval; jinak chyba ještě před voláním modelu (databáze by záznam odmítla).
     */
    public static function companyFor(Prompt $prompt): ?string
    {
        return CompanyContext::current() ?? ($prompt->purpose === self::EVAL ? null : throw new LogicException(sprintf(
            'Volání modelu (%s) nemá firmu: obal ho do CompanyContext::scope(). Bez firmy smí jen eval.',
            mb_substr($prompt->purpose, 0, 64),
        )));
    }

    /**
     * Zapíše záznam vlastním spojením v krátké transakci, mimo transakci volajícího, aby ho
     * rollback nesmazal. Best-effort: když zápis selže, nahlásí se bez obsahu promptu
     * a volání modelu se tím nezkazí.
     */
    public static function record(?string $companyId, Prompt $prompt, Measurement $call): void
    {
        try {
            $now = CarbonImmutable::now();
            $usage = $call->reply?->usage;
            $write = fn () => self::on(Connections::LOG)->create([
                'company_id' => $companyId,
                'purpose' => $prompt->purpose,
                'provider' => $call->provider,
                'model' => $call->model,
                'status' => $call->error === null ? 'ok' : 'failed',
                'stop_reason' => $call->reply?->stopReason->value,
                'request' => $prompt->toArray(),
                'response' => $call->reply?->toArray(),
                'error' => $call->error?->getMessage(),
                'input_tokens' => $usage->inputTokens ?? 0,
                'output_tokens' => $usage->outputTokens ?? 0,
                'cache_read_tokens' => $usage->cacheReadTokens ?? 0,
                'cache_write_tokens' => $usage->cacheWriteTokens ?? 0,
                'cost_microusd' => $call->costMicroUsd,
                'latency_ms' => $call->latencyMs,
                'first_text_ms' => $call->firstTextMs,
                'created_at' => $now,
                'retain_until' => $now->addDays(Config::integer('ai.calls.retention_days')),
            ]);

            // Transakce i bez firmy: chyba zápisu nesmí zablokovat případnou transakci na
            // logovacím spojení. RLS čte firmu z `app.company_id` tohoto spojení.
            $companyId === null
                ? DB::connection(Connections::LOG)->transaction($write)
                : CompanyContext::run($companyId, $write, Connections::LOG);
        } catch (Throwable $e) {
            report(ModelCallNotRecorded::from($call->model, $prompt->purpose, $e));
        }
    }

    /**
     * Maže retenční role: aplikace záznamy jiných firem nevidí a mazat nesmí žádné.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on(Connections::RETENTION)->where('retain_until', '<=', now());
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
