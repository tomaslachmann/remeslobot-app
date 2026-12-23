<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ObservesUsage;
use App\Domain\Ai\Internal\Transport\RetryOffer;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\Transport;
use App\Domain\Ai\Internal\Transport\TransportFailed;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Usage;
use Closure;
use Generator;
use Throwable;

/**
 * Adaptér poskytovatele: překladač formátu API a transport. Podle poskytovatele ani formátu
 * se nevětví; to, co se liší, je v překladači a transportu.
 *
 * Do {@see ModelFailed} balí všechno, co vyhodí překladač, transport, síť nebo stream, i nečekanou
 * chybu (`TypeError` z události v nečekaném tvaru). Výjimka z `$onEvent` volajícího vzniká
 * mimo ně a projde beze změny.
 *
 * Když tělo streamu skončí dřív než odpověď (přerušené spojení, konec bez důvodu zastavení)
 * a transport má další pokus, nabídku přijme ({@see RetryOffer}), přerušený pokus zahodí celý a čte
 * nový od začátku: z částečné odpovědi nevznikne text ani volání nástroje. Jde to jen, dokud z pokusu
 * nic neodešlo volajícímu; co už odešlo, vzít zpět nejde a volání selže jako bez opakování.
 * Spotřebu přerušených pokusů přičte ke spotřebě volání, protože ji poskytovatel účtuje.
 */
final readonly class ProviderModel implements Model, ObservesUsage
{
    /**
     * @param  string  $provider  jméno poskytovatele do chybových zpráv
     */
    public function __construct(
        private string $provider,
        private Translator $translator,
        private Transport $transport,
    ) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        $delivered = false;
        $forward = $onEvent === null ? null : function (Event $event) use ($onEvent, &$delivered): void {
            $delivered = true;
            $onEvent($event);
        };

        return $this->replyWithUsage($prompt, $forward, static function (): void {}, static function () use (&$delivered): bool {
            return ! $delivered;
        });
    }

    public function replyWithUsage(Prompt $prompt, ?Closure $onEvent, Closure $onUsage, Closure $mayRetry): Reply
    {
        try {
            $request = $this->translator->request($prompt);
            [$assembler, $decoder] = $this->attempt($prompt);
        } catch (Throwable $e) {
            throw $this->failed($e);
        }

        /** @var Usage|null $spent spotřeba přerušených pokusů; poskytovatel ji účtuje, i když se odpověď zahodila */
        $spent = null;

        foreach ($this->read($this->transport->stream($request)) as $event) {
            if ($event instanceof RetryOffer) {
                // Odpověď je celá, i když spojení spadlo těsně za jejím koncem: zaplacená se nezahazuje.
                if ($assembler->stopped()) {
                    break;
                }

                // Bez přijetí transport stream ukončí, po přerušení chybou čtení.
                if (! $event->available || ! $mayRetry()) {
                    continue;
                }

                $event->accept();
                // I pokus bez ohlášené spotřeby se počítá, aby záznam věděl, že spotřeba není úplná.
                $spent = self::total($spent, $assembler->observedUsage() ?? new Usage);

                try {
                    [$assembler, $decoder] = $this->attempt($prompt);
                } catch (Throwable $e) {
                    throw $this->failed($e);
                }

                continue;
            }

            try {
                $decoder->add($event);
            } catch (Throwable $e) {
                $this->observe($assembler, $spent, $onUsage);

                throw $this->failed($e);
            }

            $this->observe($assembler, $spent, $onUsage);

            foreach ($assembler->drain() as $out) {
                $onEvent?->__invoke($out);
            }
        }

        try {
            $reply = $decoder->finish();
        } catch (Throwable $e) {
            throw $this->failed($e);
        }

        return $spent === null ? $reply : new Reply($reply->content, $reply->stopReason, $spent->plus($reply->usage));
    }

    /**
     * Čisté skládání odpovědi pro jeden pokus: z přerušeného pokusu se do dalšího nic nepřenese.
     *
     * @return array{ReplyAssembler, Decoder}
     */
    private function attempt(Prompt $prompt): array
    {
        $assembler = new ReplyAssembler;

        return [$assembler, $this->translator->decoder($assembler, $prompt)];
    }

    /**
     * @param  Closure(Usage): void  $onUsage
     */
    private function observe(ReplyAssembler $assembler, ?Usage $spent, Closure $onUsage): void
    {
        $total = self::total($spent, $assembler->observedUsage());

        if ($total !== null) {
            $onUsage($total);
        }
    }

    /**
     * Spotřeba pokusu včetně přerušených pokusů před ním; `null`, dokud pokus žádnou neohlásil.
     */
    private static function total(?Usage $spent, ?Usage $observed): ?Usage
    {
        return $observed === null ? null : $spent?->plus($observed) ?? $observed;
    }

    /**
     * Události streamu. Co vyhodí čtení streamu (transport, síť, useknutý nebo poškozený stream),
     * je selhání poskytovatele. Výjimka z kódu, který události zpracovává (`$onEvent` volajícího),
     * sem nepatří a projde beze změny.
     *
     * @param  iterable<int, SseEvent|RetryOffer>  $events
     * @return Generator<int, SseEvent|RetryOffer>
     */
    private function read(iterable $events): Generator
    {
        $iterator = (static function () use ($events): Generator {
            yield from $events;
        })();

        while (true) {
            try {
                if (! $iterator->valid()) {
                    return;
                }
                $event = $iterator->current();
            } catch (Throwable $e) {
                throw $this->failed($e);
            }

            yield $event;

            try {
                $iterator->next();
            } catch (Throwable $e) {
                throw $this->failed($e);
            }
        }
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        $this->translator->assertSupports($thinking, $effort);
    }

    private function failed(Throwable $e): ModelFailed
    {
        $reason = "{$this->provider}: {$e->getMessage()}";

        // Výpadek pozná transport (spojení, stav) nebo překladač (chyba ohlášená uvnitř streamu); tady se jen nese dál.
        $outage = ($e instanceof TransportFailed && $e->outage) || ($e instanceof ModelFailed && $e->unavailable);

        return $outage ? ModelFailed::unavailable($reason, $e) : ModelFailed::because($reason, $e);
    }
}
