<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Replies\AiDisclosure;
use App\Domain\Assistant\Replies\CustomerOutbox;
use App\Domain\Assistant\Replies\OutgoingMessage;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Režim zákazník (návrh §1.5): odpověď zákazníkovi, který napsal z výlohy, mailem, SMS nebo
 * sdílením. Haiku-třída nastavení (`effort: low`, `thinking: off`), jeden nástroj na odpověď,
 * strop 5 volání nástrojů.
 *
 * Zákazníkovi vede jen `reply_customer` s tvrzeními, nebo šablona z kódu (invariant §1.3);
 * text modelu mimo nástroj ne. `reply_customer` přinese #104, do té doby tah v tomto režimu
 * vždy končí zálohou invariantu: zákazník dostane šablonu předání (první zpráva kanálu
 * s oznámením AI) a řemeslník otázku.
 */
final readonly class CustomerMode implements TurnMode
{
    public const string HANDOFF_TEMPLATE = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

    public function __construct(
        private Container $container,
        private AiDisclosure $disclosure,
        private TurnHandoff $handoff,
    ) {}

    public function name(): string
    {
        return AssistantMode::Customer->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Customer;
    }

    public function toolCallLimit(): int
    {
        return 5;
    }

    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    public function thinking(): Thinking
    {
        return Thinking::Off;
    }

    public function effort(): Effort
    {
        return Effort::Low;
    }

    public function parallelToolCalls(): bool
    {
        return false;
    }

    public function sources(): array
    {
        return ['storefront', 'email', 'sms', 'share'];
    }

    public function handoffQuestion(): string
    {
        return 'Zákazník čeká na odpověď, kterou mu sám dát nemůžu. Odpovíte mu?';
    }

    public function finish(TurnEnd $end): void
    {
        $this->handoff->ask($end->turn, $this->handoffQuestion());

        if (! $this->container->bound(CustomerOutbox::class)) {
            Log::warning('Odchozí zprávy zatím nejsou (#36), šablona předání zákazníkovi neodešla.', ['turn_id' => $end->turn->id]);

            return;
        }

        $channel = $end->inputs->last()->source;
        $result = $this->container->make(CustomerOutbox::class)->send(
            Actor::assistant($end->turn->companyId),
            new OutgoingMessage($end->turn->subjectId, $channel, $this->disclosure->prefixed($end->turn, $channel, self::HANDOFF_TEMPLATE), InitiatedBy::Reply),
            TurnKey::final($end->turn->id),
        );

        if (! $result->ok()) {
            throw new RuntimeException("Šablonu předání z tahu {$end->turn->id} nešlo předat odchozím zprávám: {$result->reason}.");
        }
    }
}
