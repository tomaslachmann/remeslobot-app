<?php

namespace App\Domain\Evals\Kinds\Turn\Background;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\Isolation\EvalTransport;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;

/**
 * Odchozí zprávy firmy běhu projdou dispečerem ({@see Dispatcher}) jako v produkci: převzetí
 * přidá oznámení AI podle týchž pravidel, výsledek se zapíše a zpráva skončí `sent` u
 * poskytovatele `eval` ({@see EvalTransport}). Simulovaný zákazník i soudce tak čtou to,
 * co by zákazník dostal.
 *
 * Každou zprávu dispečer vezme ve chvíli, kdy by odešla v produkci (konec okna na vrácení,
 * tichých hodin). Eval na ni nečeká: hodiny aplikace posune na tu chvíli jen po dobu převzetí
 * a odeslání téže zprávy.
 */
final readonly class OutboundDelivery
{
    public function __construct(private Container $container) {}

    /**
     * Pustí dispečera nad každou zprávou firmy ve frontě. Vrátí, kolik zpráv se pohnulo: opustilo
     * frontu (odeslaná, stažená), nebo je tiché hodiny podržely do pozdějška (další kolo je vezme
     * v novém čase). Zpráva, se kterou dispečer nic neudělal (kanál bez odeslání), se nepočítá.
     */
    public function deliver(TurnWorld $world): int
    {
        // Sestaví se až teď, s odesláním kanálů z izolace eval sady.
        $dispatcher = $this->container->make(Dispatcher::class);
        $moved = 0;

        foreach ($this->queued($world) as $message) {
            self::at(self::due($message), fn () => $dispatcher->run($world->companyId, $message->id));
            $after = $world->read(fn () => RoomMessage::query()->find($message->id));

            if ($after === null || $after->status !== OutboundStatus::Queued || self::heldUntil($after) !== self::heldUntil($message)) {
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * Proč zprávy firmy po doručení zůstaly ve frontě (jedna věta na zprávu); prázdné = nic.
     *
     * @return list<string>
     */
    public function stuck(TurnWorld $world): array
    {
        $transports = $this->container->make(Transports::class);

        return array_map(fn (RoomMessage $message) => $transports->find($message->channel) === null
            ? "kanál {$message->channel} nemá odeslání, eval zprávu nedoručí a případ nad ním zatím nejde pustit"
            : "kanál {$message->channel}: dispečer zprávu {$message->id} nevzal", $this->queued($world));
    }

    /** @return list<RoomMessage> */
    private function queued(TurnWorld $world): array
    {
        return array_values($world->read(fn () => RoomMessage::query()
            ->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Queued)
            ->orderBy('created_at')->orderBy('id')->get()->all()));
    }

    /** Kdy by zpráva odešla: konec okna na vrácení, nebo tichých hodin, které ji drží. */
    private static function due(RoomMessage $message): ?CarbonImmutable
    {
        return $message->held_until !== null && ($message->dispatch_after === null || $message->held_until > $message->dispatch_after)
            ? $message->held_until
            : $message->dispatch_after;
    }

    private static function heldUntil(RoomMessage $message): ?string
    {
        return $message->held_until?->format('Y-m-d H:i:s.u');
    }

    /**
     * @param  Closure(): void  $work
     *
     * @param-immediately-invoked-callable $work
     */
    private static function at(?CarbonImmutable $due, Closure $work): void
    {
        $previous = Carbon::getTestNow();

        if ($due !== null && $due->isFuture()) {
            Carbon::setTestNow($due);
        }

        try {
            $work();
        } finally {
            Carbon::setTestNow($previous);
        }
    }
}
