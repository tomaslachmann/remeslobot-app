<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\ObservesUsage;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\Transport;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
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
        return $this->replyWithUsage($prompt, $onEvent, static function (): void {});
    }

    public function replyWithUsage(Prompt $prompt, ?Closure $onEvent, Closure $onUsage): Reply
    {
        $assembler = new ReplyAssembler;

        try {
            $request = $this->translator->request($prompt);
            $decoder = $this->translator->decoder($assembler, $prompt);
        } catch (Throwable $e) {
            throw $this->failed($e);
        }

        foreach ($this->read($this->transport->stream($request)) as $event) {
            try {
                $decoder->add($event);
            } catch (Throwable $e) {
                if ($assembler->observedUsage() !== null) {
                    $onUsage($assembler->observedUsage());
                }

                throw $this->failed($e);
            }

            if ($assembler->observedUsage() !== null) {
                $onUsage($assembler->observedUsage());
            }

            foreach ($assembler->drain() as $out) {
                $onEvent?->__invoke($out);
            }
        }

        try {
            return $decoder->finish();
        } catch (Throwable $e) {
            throw $this->failed($e);
        }
    }

    /**
     * Události streamu. Co vyhodí čtení streamu (transport, síť, useknutý nebo poškozený stream),
     * je selhání poskytovatele. Výjimka z kódu, který události zpracovává (`$onEvent` volajícího),
     * sem nepatří a projde beze změny.
     *
     * @param  iterable<int, SseEvent>  $events
     * @return Generator<int, SseEvent>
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
        return ModelFailed::because("{$this->provider}: {$e->getMessage()}", $e);
    }
}
