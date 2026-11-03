<?php

namespace App\Domain\Evals\Kinds\Turn\Background;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Events\EventConsumers;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Práci, kterou v produkci po tahu udělají jiné procesy, pustí eval hned ve svém procesu
 * (v izolaci sady, {@see Isolation}):
 * - konzumenti logu událostí zpracují, co zapsaly tahy a odeslání. Joby, které pošlou (třeba
 *   tah ze spouštěče tahů), jdou do prázdné fronty; tahy pouští eval sám. V logu tak po běhu
 *   nezůstane nic, co by později zpracoval `events:work` a spustil skutečný tah mimo rozpočet;
 * - odchozí zprávy firmy běhu doručí dispečer ({@see OutboundDelivery}).
 *
 * Opakuje obojí, dokud je co dělat. Konzument, který nad událostí firmy běhu selhal, je chyba
 * běhu: jeho události by zůstaly nezpracované.
 */
final readonly class BackgroundWork
{
    /** Nejvýš tolik kol konzumentů a odeslání po sobě (pojistka proti zacyklení). */
    private const int MAX_ROUNDS = 10;

    public function __construct(
        private Container $container,
        private OutboundDelivery $delivery,
    ) {}

    public function settle(TurnWorld $world): void
    {
        $consumers = $this->container->make(EventConsumers::class);

        for ($round = 1; $consumers->run() + $this->delivery->deliver($world) > 0; $round++) {
            if ($round >= self::MAX_ROUNDS) {
                throw new RuntimeException(sprintf('Po %d kolech pořád čekají události nebo odchozí zprávy.', $round));
            }
        }

        foreach ($consumers->blocked() as $block) {
            if (($block->company_id ?? null) === $world->companyId) {
                throw new RuntimeException(sprintf('Konzument %s selhal nad událostí firmy běhu (podrobnosti v logu).', is_string($block->consumer ?? null) ? $block->consumer : '?'));
            }
        }
    }
}
