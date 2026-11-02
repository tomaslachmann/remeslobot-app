<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use Closure;
use Throwable;

/**
 * Obal kolem libovolného adaptéru, který každé volání změří (latence, čas do prvního textu,
 * cena) a předá k zaznamenání {@see ModelCall::record()}. Zaznamená i selhání.
 *
 * Firma záznamu je firma ze `CompanyContext::scope()` volajícího; transakci volání
 * nepotřebuje a neotevírá. Bez firmy smí jen eval ({@see ModelCall::companyFor()}).
 */
final readonly class RecordingModel implements Model
{
    public function __construct(
        private Model $inner,
        private string $provider,
        private string $model,
        private Pricing $pricing,
    ) {}

    public function reply(Prompt $prompt, ?Closure $onText = null): Reply
    {
        return $this->measure($prompt, $onText)->reply();
    }

    /**
     * Zavolá model, změří a zaznamená volání. Selhání modelu nevyhodí, vrátí ho v měření;
     * výjimku z `$onText` volajícího pošle dál beze změny.
     *
     * @param  (Closure(string): void)|null  $onText
     */
    public function measure(Prompt $prompt, ?Closure $onText = null): Measurement
    {
        $companyId = ModelCall::companyFor($prompt);
        $started = hrtime(true);
        $firstText = null;
        /** @var Throwable|null $callerFailed nastaví `$forward`, když selže `$onText` volajícího */
        $callerFailed = null;

        $forward = function (string $text) use ($onText, $started, &$firstText, &$callerFailed): void {
            $firstText ??= self::msSince($started);

            if ($onText === null) {
                return;
            }

            try {
                $onText($text);
            } catch (Throwable $e) {
                $callerFailed = $e;

                throw $e;
            }
        };

        try {
            $reply = $this->inner->reply($prompt, $forward);
            $error = null;
        } catch (Throwable $e) {
            $reply = null;
            $error = match (true) {
                $callerFailed !== null => ModelFailed::because('Odpověď přerušil volající.', $callerFailed),
                $e instanceof ModelFailed => $e,
                default => ModelFailed::because($e->getMessage(), $e),
            };
        }

        $call = new Measurement(
            provider: $this->provider,
            model: $this->model,
            reply: $reply,
            error: $error,
            latencyMs: self::msSince($started),
            firstTextMs: $firstText,
            costMicroUsd: $reply === null ? null : $this->pricing->microUsd($this->model, $reply->usage),
        );

        ModelCall::record($companyId, $prompt, $call);

        if ($callerFailed !== null) {
            throw $callerFailed;
        }

        return $call;
    }

    private static function msSince(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
