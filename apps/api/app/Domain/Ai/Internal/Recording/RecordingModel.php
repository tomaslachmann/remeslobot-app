<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ObservesUsage;
use App\Domain\Ai\Internal\Schemas\ReplyCheck;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\FailureCategory;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Usage;
use App\Support\Database\Jsonb;
use App\Support\Database\NulInJsonb;
use App\Support\Logging\SafeLog;
use Closure;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Obal kolem libovolného adaptéru, který každé volání změří (latence, čas do prvního textu,
 * cena), zaznamená {@see ModelCall::record()} a vrátí odpověď s id záznamu. Zaznamená i selhání.
 * Stream ukončí událostí `done` až po zápisu záznamu, nebo `error`, když volání selhalo; `error`
 * nese jen kategorii, detail chyby jde do záznamu.
 *
 * Záznam je best-effort, kromě tahu parťáka ({@see Prompt::PURPOSE_TURN}): odpověď tahu bez
 * záznamu je selhání volání, aby se nástroje neprovedly a tah se neobnovoval naslepo (ADR 0041).
 * Útrata best-effort není: bez záznamu ji dopíše fronta ({@see ModelCall::record()}).
 *
 * Firma záznamu je firma ze `CompanyContext::actingFor()` volajícího; transakci volání
 * nepotřebuje a neotevírá. Bez firmy smí jen eval ({@see ModelCall::companyFor()}).
 *
 * Prompt bez úsilí dostane výchozí úsilí z konfigurace ještě před voláním, takže záznam
 * obsahuje úsilí, se kterým se opravdu volalo.
 *
 * Připojený měřič ({@see CallMeters}, eval sada) se zeptá před každým voláním, jestli se smí
 * volat, a po zápisu záznamu dostane měření.
 *
 * Hlášení jdou přes {@see SafeLog}: rozbitý log nesmí shodit zaplacené volání ani jeho útratu.
 *
 * Odpověď ověří proti schématům promptu ({@see ReplyCheck}) pro každý adaptér na jednom místě.
 * Odpověď mimo schéma je selhání (`error` s kategorií `provider`), ale záznam ji nese i s tokeny
 * a cenou, protože se utratila.
 */
final readonly class RecordingModel implements Model
{
    /**
     * @param  Effort|null  $defaultEffort  úsilí pro prompt, který žádné nemá (`AI_EFFORT`)
     */
    public function __construct(
        private Model $inner,
        private string $provider,
        private string $model,
        private Pricing $pricing,
        private ?Effort $defaultEffort = null,
        private ?CallMeters $meters = null,
    ) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        return $this->measure($prompt, $onEvent)->reply();
    }

    /**
     * Zavolá model, změří a zaznamená volání. Selhání modelu ({@see ModelFailed}) nevyhodí,
     * vrátí ho v měření. Cokoli jiného (výjimka z `$onEvent` volajícího, chyba v kódu)
     * zaznamená jako selhání a vyhodí beze změny.
     *
     * @param  (Closure(Event): void)|null  $onEvent
     */
    public function measure(Prompt $prompt, ?Closure $onEvent = null): CallMeasurement
    {
        $companyId = ModelCall::companyFor($prompt);
        $this->meters?->admit($prompt);

        if ($prompt->effort === null && $this->defaultEffort !== null) {
            $prompt = $prompt->withEffort($this->defaultEffort);
        }

        $started = hrtime(true);
        $firstText = null;
        /** @var Throwable|null $callerFailed nastaví `$forward`, když selže `$onEvent` volajícího */
        $callerFailed = null;
        $delivered = false;

        $forward = function (Event $event) use ($onEvent, $started, &$firstText, &$callerFailed, &$delivered): void {
            if ($event instanceof TextDelta) {
                $firstText ??= self::msSince($started);
            }

            if ($onEvent === null) {
                return;
            }

            $delivered = true;

            try {
                $onEvent($event);
            } catch (Throwable $e) {
                $callerFailed = $e;

                throw $e;
            }
        };

        $usage = null;
        $observe = static function (Usage $observed) use (&$usage): void {
            $usage = $observed;
        };
        $mayRetry = static function () use (&$delivered, &$firstText): bool {
            $firstText = $delivered ? $firstText : null;

            return ! $delivered;
        };

        try {
            $reply = $this->inner instanceof ObservesUsage
                ? $this->inner->replyWithUsage($prompt, $forward, $observe, $mayRetry)
                : $this->inner->reply($prompt, $forward);
        } catch (Throwable $e) {
            $failure = $callerFailed === null ? $e : new RuntimeException('Odpověď přerušil volající.', previous: $callerFailed);
            $call = CallMeasurement::failed($this->provider, $this->model, $failure, self::msSince($started), $firstText, $usage, $usage === null ? null : $this->pricing->microUsd($this->model, $usage));
            $callId = $this->record($companyId, $prompt, $call);
            if ($callId !== null) {
                $call = $call->recordedAs($callId);
            }

            if ($callerFailed !== null || ! $e instanceof ModelFailed) {
                $this->meters?->measured($prompt, $call);

                throw $callerFailed ?? $e;
            }

            return $this->finish($prompt, $call, $onEvent, FailureCategory::Provider);
        }

        $call = CallMeasurement::replied(
            $this->provider,
            $this->model,
            $reply,
            self::msSince($started),
            $firstText,
            $this->pricing->microUsd($this->model, $reply->usage),
        );
        $category = FailureCategory::Provider;
        try {
            Jsonb::encode(Codec::response($reply));
            $violations = self::violations($prompt, $reply);
            if ($violations !== []) {
                $call = $call->failedWith(ModelFailed::because('Odpověď neodpovídá schématu: '.implode('; ', $violations)));
            }
        } catch (NulInJsonb) {
            $call = $call->failedWith(ModelFailed::because(NulInJsonb::REASON), discardResponse: true);
        } catch (JsonException $e) {
            $call = $call->failedWith(ModelFailed::because('Odpověď modelu nelze zapsat jako JSON: '.$e->getMessage()), discardResponse: true);
        }

        $callId = $this->record($companyId, $prompt, $call);

        if ($callId !== null) {
            $call = $call->recordedAs($callId);
        } elseif ($prompt->purpose === Prompt::PURPOSE_TURN && $call->answer() !== null) {
            $call = $call->failedWith(ModelFailed::because('Volání tahu se nepodařilo zaznamenat, odpověď se nepoužije.'));
            $category = FailureCategory::NotRecorded;
        }

        return $this->finish($prompt, $call, $onEvent, $category);
    }

    /**
     * Výchozí úsilí z konfigurace platí i pro dotaz na schopnosti, stejně jako pro volání.
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        $this->inner->assertSupports($thinking, $effort ?? $this->defaultEffort);
    }

    /**
     * Porušení schémat v odpovědi. Když kontrola sama selže (schéma, které prošlo kompilací, přesto
     * nejde použít), je to porušení taky: volání je zaplacené a útrata se musí zaznamenat.
     *
     * @return list<string>
     */
    private static function violations(Prompt $prompt, Reply $reply): array
    {
        try {
            return ReplyCheck::violations($prompt, $reply);
        } catch (Throwable $e) {
            SafeLog::report($e);

            return ['kontrola schématu selhala: '.$e->getMessage()];
        }
    }

    /**
     * Zapíše záznam; když to nejde, nahlásí to (bez obsahu promptu) a vrátí `null`.
     */
    private function record(?string $companyId, Prompt $prompt, CallMeasurement $call): ?string
    {
        try {
            return ModelCall::record($companyId, $prompt, $call, CallSpend::of($call, $this->pricing, $prompt));
        } catch (ModelCallNotRecorded $e) {
            SafeLog::report($e);

            return null;
        }
    }

    /**
     * @param  (Closure(Event): void)|null  $onEvent
     * @param  FailureCategory  $category  kategorie události `error`, když volání nemá odpověď
     */
    private function finish(Prompt $prompt, CallMeasurement $call, ?Closure $onEvent, FailureCategory $category): CallMeasurement
    {
        $this->meters?->measured($prompt, $call);
        $reply = $call->answer();

        $onEvent?->__invoke($reply === null ? new Failed($category) : new Done($reply->stopReason));

        return $call;
    }

    private static function msSince(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
