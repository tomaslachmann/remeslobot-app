<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Obal kolem libovolného adaptéru, který každé volání změří (latence, čas do prvního textu,
 * cena) a předá k zaznamenání {@see ModelCall::record()}. Zaznamená i selhání.
 *
 * Firma záznamu je firma ze `CompanyContext::actingFor()` volajícího; transakci volání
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
     * Zavolá model, změří a zaznamená volání. Selhání modelu ({@see ModelFailed}) nevyhodí,
     * vrátí ho v měření. Cokoli jiného (výjimka z `$onText` volajícího, chyba v kódu)
     * zaznamená jako selhání a vyhodí beze změny.
     *
     * @param  (Closure(string): void)|null  $onText
     */
    public function measure(Prompt $prompt, ?Closure $onText = null): CallMeasurement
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
        } catch (Throwable $e) {
            $failure = $callerFailed === null ? $e : new RuntimeException('Odpověď přerušil volající.', previous: $callerFailed);
            $call = CallMeasurement::failed($this->provider, $this->model, $failure, self::msSince($started), $firstText);
            ModelCall::record($companyId, $prompt, $call);

            if ($callerFailed !== null || ! $e instanceof ModelFailed) {
                throw $callerFailed ?? $e;
            }

            return $call;
        }

        $call = CallMeasurement::replied(
            $this->provider,
            $this->model,
            $reply,
            self::msSince($started),
            $firstText,
            $this->pricing->microUsd($this->model, $reply->usage),
        );
        ModelCall::record($companyId, $prompt, $call);

        return $call;
    }

    private static function msSince(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
