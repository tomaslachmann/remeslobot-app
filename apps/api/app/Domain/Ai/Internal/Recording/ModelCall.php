<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Canonical\Codec;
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
 * Záznam jednoho volání modelu. Vstup (`request`) a výstup (`response`) jsou v kanonickém formátu
 * portu ({@see Codec}, s `format_version`), obrázky jen jako odkaz a otisk. Obsahuje osobní údaje, proto má krátkou
 * retenci (`retain_until`, nejvýš 30 dní, ADR 0040), maže se každou hodinu plánovaným `model:prune` a zaniká
 * s firmou. `created_at` i `retain_until` počítá databáze (trigger `model_calls_timestamps`)
 * z jejího času a z `retention_days`; čas z aplikace se nepoužije.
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
 * @property string $request kanonický JSON
 * @property string|null $response kanonický JSON
 * @property string|null $error
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_5m_tokens
 * @property int $cache_write_1h_tokens
 * @property int|null $cost_microusd cena dostupné usage; u partial nemusí být konečná
 * @property string $usage_state unknown, partial nebo complete
 * @property int $latency_ms
 * @property int|null $first_text_ms
 * @property int $retention_days
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $retain_until
 */
final class ModelCall extends Model
{
    use HasUuids, MassPrunable;

    public $timestamps = false;

    protected $table = 'model_calls';

    protected $guarded = [];

    /**
     * Firma, za kterou se volání zaznamená: firma ze `CompanyContext::actingFor()`. Bez firmy
     * smí jen eval; jinak chyba ještě před voláním modelu (databáze by záznam odmítla).
     */
    public static function companyFor(Prompt $prompt): ?string
    {
        return CompanyContext::current() ?? ($prompt->purpose === Prompt::PURPOSE_EVAL ? null : throw new LogicException(sprintf(
            'Volání modelu (%s) nemá firmu: obal ho do CompanyContext::actingFor(). Bez firmy smí jen eval.',
            mb_substr($prompt->purpose, 0, 64),
        )));
    }

    /**
     * Zapíše záznam vlastním spojením v krátké transakci, mimo transakci volajícího, aby ho
     * rollback nesmazal, a vrátí jeho id. Co s nezapsaným záznamem, rozhoduje volající
     * ({@see RecordingModel}): v tahu je to selhání volání, jinak se jen nahlásí.
     *
     * Jiné spojení znamená i jinou transakci, která nevidí nic necommitnutého a čeká na zámky
     * volajícího: cizí klíč na `companies` potřebuje sdílený zámek řádku firmy. Model proto
     * nevolej se zamčenou firmou (`lockForUpdate`): zápis čeká na zámek a po `lock_timeout`
     * spojení selže, místo aby proces čekal sám na sebe. Ani v transakci, která firmu teprve
     * zakládá: firmu zápis ještě nevidí, takže hned selže na cizím klíči (23503).
     *
     * @throws ModelCallNotRecorded bez obsahu promptu, když se záznam nepovede zapsat
     */
    public static function record(?string $companyId, Prompt $prompt, CallMeasurement $call): string
    {
        try {
            // I odpověď, která se nesmí použít: její tokeny a cena se utratily.
            $reply = $call->received();
            $usage = $call->usage();
            $write = fn (): string => self::on(Connections::LOG)->create([
                'company_id' => $companyId,
                'purpose' => $prompt->purpose,
                'provider' => $call->provider,
                'model' => $call->model,
                'status' => $call->failure() === null ? 'ok' : 'failed',
                'stop_reason' => $reply?->stopReason->value,
                'request' => Codec::toCanonical($prompt),
                'response' => $reply === null ? null : Codec::toCanonical($reply),
                'error' => $call->failure()?->getMessage(),
                'input_tokens' => $usage->inputTokens ?? 0,
                'output_tokens' => $usage->outputTokens ?? 0,
                'cache_read_tokens' => $usage->cacheReadTokens ?? 0,
                'cache_write_5m_tokens' => $usage->cacheWrite5mTokens ?? 0,
                'cache_write_1h_tokens' => $usage->cacheWrite1hTokens ?? 0,
                'cost_microusd' => $call->costMicroUsd,
                'usage_state' => ($usage === null ? UsageState::Unknown : ($reply === null ? UsageState::Partial : UsageState::Complete))->value,
                'latency_ms' => $call->latencyMs,
                'first_text_ms' => $call->firstTextMs,
                'retention_days' => Config::integer('ai.calls.retention_days'),
            ])->id;

            // Transakce i bez firmy: chyba zápisu nesmí zablokovat případnou transakci na
            // logovacím spojení. RLS čte firmu z `app.company_id` tohoto spojení.
            return $companyId === null
                ? DB::connection(Connections::LOG)->transaction($write)
                : CompanyContext::run($companyId, $write, Connections::LOG);
        } catch (Throwable $e) {
            throw ModelCallNotRecorded::from($call->model, $prompt->purpose, $e);
        }
    }

    /**
     * Maže retenční role: aplikace záznamy jiných firem nevidí a mazat nesmí žádné.
     * Čas bere z databáze, stejně jako `retain_until`.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on(Connections::RETENTION)->whereRaw('retain_until <= now()');
    }

    protected function casts(): array
    {
        return [
            'retain_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
