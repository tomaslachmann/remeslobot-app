<?php

namespace App\Domain\Assistant\Outgoing\InstructedMessage;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;

/**
 * Vlastní zpráva zákazníkovi z rozhovoru s řemeslníkem (`write_customer` v tahu řemeslníka, #1997): stejná kontrola
 * zahajované zprávy a stejné pokusy jako u Hlídače ({@see WatcherMessageChannel}, skládá se z něj), jen cesta po neúspěchu
 * je karta se zněním (`draft_customer_message`), protože s řemeslníkem Bára právě mluví. Tah chybou nekončí. Zálohu kanál nemá.
 * Slova řemeslníka z tohoto tahu, na která zpráva odkáže, jsou v podkladech kontroly (`tradesman_said`, #1997 díl 2c).
 */
final readonly class InstructedMessageChannel implements OutgoingChannel
{
    public const string NAME = 'instructed_message';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string INSTEAD = 'Když ten údaj umíš zjistit nástrojem, přečti si ho teď znovu a zprávu přepiš; jinak ji připrav na kartu se zněním (draft_customer_message), ať ji řemeslník schválí.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Když to má zákazník dostat, připrav to na kartu se zněním (draft_customer_message), nebo řemeslníkovi řekni, že to neodešlo.';

    /** Společný základ s Hlídačem: kontrola, počítání pokusů, podklady; jiné jsou jen texty po neúspěchu. */
    public function __construct(private WatcherMessageChannel $base) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return $this->base->checkKind();
    }

    public function limits(): Limits
    {
        $base = $this->base->limits();

        return new Limits($base->findings, $base->formal, self::NO_ATTEMPTS, $base->endsTurn);
    }

    public function tally(): Tally
    {
        return $this->base->tally();
    }

    public function unsent(): string
    {
        return $this->base->unsent();
    }

    public function finding(string $listed): Malformed
    {
        $reason = (string) $this->base->finding($listed)->reason;

        return new Malformed("{$reason} ".self::INSTEAD, $reason);
    }

    public function replayed(): string
    {
        return $this->base->replayed();
    }

    public function checks(AssistantTurn $turn, Draft $draft): bool
    {
        return $this->base->checks($turn, $draft);
    }

    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        return $this->base->evidence($turn, $draft);
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return $this->base->fallback($turn, $draft);
    }
}
