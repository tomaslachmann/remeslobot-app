<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallRecord;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Domain\Ai\Internal\Spending\RecoverCompanySpend;
use App\Domain\Ai\Internal\Spending\SpendAlarms;
use App\Domain\Ai\Internal\Spending\WatchCompanySpend;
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
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Záznam jednoho volání modelu (tvar sloupců {@see CallRecord}). Vstup (`request`) a výstup (`response`) jsou v kanonickém formátu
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
 * @property int $cache_write_short_tokens
 * @property int $cache_write_long_tokens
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
     * Útrata firmy ({@see CompanySpendDay}) se přičte v téže transakci. Její zápis není best-effort:
     * když transakce selže, dopíše ji fronta s opakováním a alarmem ({@see RecoverCompanySpend}).
     * Placené volání pak zařadí hlídání stropů útraty ({@see WatchCompanySpend}).
     *
     * @throws ModelCallNotRecorded bez obsahu promptu, když se záznam nepovede zapsat
     */
    public static function record(?string $companyId, Prompt $prompt, CallMeasurement $call, CallSpend $spend): string
    {
        if ($companyId !== null && $spend->unpricedModel) {
            SpendAlarms::unpricedCall($companyId, $call->model, $prompt->purpose);
        }

        // Id předem: fronta podle něj pozná transakci, která se commitla, i když se to klient nedozvěděl.
        $id = (string) Str::uuid7();

        try {
            $columns = CallRecord::columns($prompt, $call);
            $write = function () use ($id, $companyId, $columns, $spend): void {
                self::on(Connections::LOG)->create([
                    'id' => $id,
                    'company_id' => $companyId,
                    ...$columns,
                    'retention_days' => Config::integer('ai.calls.retention_days'),
                ]);

                if ($companyId !== null) {
                    CompanySpendDay::add($spend);
                }
            };

            // Transakce i bez firmy: chyba zápisu nesmí zablokovat případnou transakci na
            // logovacím spojení. RLS čte firmu z `app.company_id` tohoto spojení.
            if ($companyId === null) {
                DB::connection(Connections::LOG)->transaction($write);
            } else {
                CompanyContext::run($companyId, $write, Connections::LOG);
            }
        } catch (Throwable $e) {
            $failure = ModelCallNotRecorded::from($call->model, $prompt->purpose, $e);

            if ($companyId !== null) {
                RecoverCompanySpend::schedule($companyId, $id, $spend, $failure->getMessage());
            }

            throw $failure;
        }

        // Až po commitu útraty a mimo transakci volajícího; zařazení nikdy nevyhodí (#1120).
        // Útrata dopsaná z fronty se zkontroluje po dalším placeném volání.
        if ($companyId !== null && $spend->costMicroUsd > 0) {
            WatchCompanySpend::schedule($companyId);
        }

        return $id;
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
