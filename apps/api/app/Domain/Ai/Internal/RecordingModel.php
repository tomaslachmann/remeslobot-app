<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Obal kolem libovolného adaptéru, který každé volání zaznamená: vstup, výstup, model, latenci,
 * tokeny a cenu. Zaznamená i selhání a výjimku pošle dál.
 *
 * Záznam je technický log (výjimka z ADR 0035): zapisuje se vlastním spojením `pgsql_log`
 * mimo transakci volajícího, aby ho rollback nesmazal, a jen jako best-effort. Když zápis
 * selže, volání modelu se tím nezkazí a do logu aplikace se nedostane obsah promptu.
 * Firma záznamu je firma z `CompanyContext` volajícího; bez kontextu (eval) je záznam bez firmy.
 */
final readonly class RecordingModel implements Model
{
    public function __construct(
        private Model $inner,
        private string $provider,
        private string $model,
        private Pricing $pricing,
        private int $retentionDays,
    ) {}

    public function reply(Prompt $prompt, ?Closure $onText = null): Reply
    {
        $started = hrtime(true);
        $firstText = null;

        $forward = function (string $text) use ($onText, $started, &$firstText): void {
            $firstText ??= self::msSince($started);
            if ($onText !== null) {
                $onText($text);
            }
        };

        try {
            $reply = $this->inner->reply($prompt, $forward);
        } catch (Throwable $e) {
            $this->record($prompt, null, self::msSince($started), $firstText, $e);

            throw $e instanceof ModelFailed ? $e : ModelFailed::because($e->getMessage(), $e);
        }

        $this->record($prompt, $reply, self::msSince($started), $firstText);

        return $reply;
    }

    private function record(Prompt $prompt, ?Reply $reply, int $latencyMs, ?int $firstTextMs, ?Throwable $error = null): void
    {
        try {
            $this->write($prompt, $reply, $latencyMs, $firstTextMs, $error);
        } catch (Throwable $e) {
            report(ModelCallNotRecorded::from($this->model, $prompt->purpose, $e));
        }
    }

    private function write(Prompt $prompt, ?Reply $reply, int $latencyMs, ?int $firstTextMs, ?Throwable $error): void
    {
        $usage = $reply?->usage;
        $companyId = CompanyContext::current();
        $connection = (new ModelCall)->getConnectionName();

        $create = fn () => ModelCall::query()->create([
            'company_id' => $companyId,
            'purpose' => $prompt->purpose,
            'provider' => $this->provider,
            'model' => $this->model,
            'status' => $error === null ? 'ok' : 'failed',
            'stop_reason' => $reply?->stopReason->value,
            'request' => $prompt->toArray(),
            'response' => $reply?->toArray(),
            'error' => $error?->getMessage(),
            'input_tokens' => $usage->inputTokens ?? 0,
            'output_tokens' => $usage->outputTokens ?? 0,
            'cache_read_tokens' => $usage->cacheReadTokens ?? 0,
            'cache_write_tokens' => $usage->cacheWriteTokens ?? 0,
            'cost_microusd' => $usage === null ? null : $this->pricing->microUsd($this->model, $usage),
            'latency_ms' => $latencyMs,
            'first_text_ms' => $firstTextMs,
            'retain_until' => now()->addDays($this->retentionDays),
        ]);

        // Vlastní transakce (savepoint): chyba zápisu nesmí zablokovat případnou transakci
        // na logovacím spojení. RLS čte firmu z kontextu, proto se otevře i na tomto spojení.
        $companyId === null
            ? DB::connection($connection)->transaction($create)
            : CompanyContext::run($companyId, $create, $connection);
    }

    private static function msSince(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
