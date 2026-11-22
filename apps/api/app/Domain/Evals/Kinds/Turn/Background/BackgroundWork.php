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
 * Kolo = konzumenti, dokud mají co zpracovat (po dávkách, i nahromaděný log), a pak odeslání.
 * Kola se opakují, dokud nějaké nic neudělá ({@see Rounds}).
 */
final readonly class BackgroundWork
{
    /** Nejvýš tolik kol konzumentů a odeslání, která něco udělají (pojistka proti zacyklení). */
    private const int MAX_ROUNDS = 10;

    /**
     * Nejvýš tolik dávek konzumentů v jednom kole (po 100 událostech na konzumenta): dožene
     * i log nového konzumenta od začátku eval databáze, nekonečné zacyklení zastaví.
     */
    private const int MAX_BATCHES = 1000;

    public function __construct(
        private Container $container,
        private OutboundDelivery $delivery,
    ) {}

    /**
     * Založí kurzory konzumentů, kteří čtou „od teď“, ještě před světem běhu. Jinak by je na čisté
     * databázi založil až úklid po prvním tahu a první běh sady by přišel o události svých tahů
     * (návrh by se nepřipsal do rozhovoru a soudce by ho neviděl, #481).
     */
    public function prepare(): void
    {
        $this->container->make(EventConsumers::class)->run();
    }

    /**
     * Udělá práci na pozadí a ověří, že po ní nic nezůstalo: odchozí zpráva ve frontě (kanál bez
     * odeslání) i konzument, který nad událostí firmy běhu selhal, jsou chyba běhu.
     */
    public function settle(TurnWorld $world): void
    {
        $this->cleanUp($world);

        $stuck = $this->delivery->stuck($world);
        if ($stuck !== []) {
            throw new RuntimeException('Odchozí zpráva zůstala ve frontě: '.implode('; ', $stuck).'.');
        }
        $blocked = $world->read(fn () => $this->container->make(EventConsumers::class)->blockedInCurrentCompany());
        if ($blocked !== []) {
            throw new RuntimeException(sprintf('Konzument %s selhal nad událostí firmy běhu (podrobnosti v logu).', implode(', ', $blocked)));
        }
    }

    /** Jen práce, bez kontrol: úklid po běhu, který spadl. */
    public function cleanUp(TurnWorld $world): void
    {
        Rounds::untilIdle(self::MAX_ROUNDS, fn () => $this->consume() + $this->delivery->deliver($world), 'Po %d kolech pořád čekají události nebo odchozí zprávy.');
    }

    /**
     * Jen konzumenti, dokud mají co zpracovat, bez odeslání zpráv: pro seed, ve kterém se má provést, co řemeslník
     * rozhodl (vyřízení karty a co z něj plyne), ale zpráva, kterou tím zařadil, má ještě čekat. Vrátí, kolik práce
     * udělali.
     */
    public function consume(): int
    {
        $consumers = $this->container->make(EventConsumers::class);

        return Rounds::untilIdle(self::MAX_BATCHES, fn () => $consumers->run(), 'Konzumenti událostí mají pořád co zpracovat po %d dávkách.');
    }
}
