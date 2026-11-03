<?php

namespace App\Domain\Evals\Kinds\Turn;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Evals\Kinds\Turn\Customer\SimulatedCustomer;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Jeden běh případu `turn`: nová firma se seedem, tahy parťáka nad místností zákazníka tak, jak
 * je pouští job (`AssistantTurns::run`, dokud zůstávají nezodpovězené zprávy), a se simulovaným
 * zákazníkem další kola. Pak trajektorie z odpovědí modelu v tazích a kontroly koncového stavu.
 *
 * Tahy běží synchronně v procesu evalu; spouštěč tahů z logu událostí ani fronta se nepoužijí
 * (příkaz pouští joby do prázdné fronty, nic se neodešle).
 */
final readonly class TurnPlay
{
    /** Nejvýš tolik tahů na jednu zprávu zákazníka, pak je běh chyba (pojistka proti zacyklení). */
    private const int MAX_TURNS_PER_MESSAGE = 5;

    public function __construct(
        private Container $container,
        private TurnWorlds $worlds,
        private SimulatedCustomer $customer,
    ) {}

    public function run(TurnCase $case, CallLedger $calls): RunResult
    {
        $world = $this->worlds->create($case->company);

        foreach ($case->fixtures as $seed) {
            $seed($world);
        }
        $this->settle($case, $world);
        $customerMessages = $case->customer === null ? 0 : $this->converse($case, $world);

        $toolCalls = array_merge(...array_map(fn (Reply $reply) => $reply->toolCalls(), $calls->replies(Prompt::PURPOSE_TURN)));
        $failures = $case->trajectory->failures($toolCalls);
        foreach ($case->outcome as $check) {
            array_push($failures, ...$check($world));
        }

        return new RunResult($failures, [
            'tools_called' => array_map(fn (ToolCall $call) => $call->name, $toolCalls),
            'customer_messages' => $customerMessages,
            'last_message' => $world->lastOutbound()['body'] ?? null,
        ]);
    }

    /**
     * Simulovaný zákazník píše, dokud nekončí, nebo nedojde na strop zpráv; po každé zprávě
     * proběhnou tahy. Vrátí, kolik zpráv napsal.
     */
    private function converse(TurnCase $case, TurnWorld $world): int
    {
        $persona = $case->customer ?? throw new RuntimeException('Případ nemá simulovaného zákazníka.');

        for ($written = 0; $written < $persona->maxMessages; $written++) {
            $message = $this->customer->next($persona, $world);

            if ($message === null) {
                return $written;
            }
            $world->receiveFromCustomer($message);
            $this->settle($case, $world);
        }

        return $written;
    }

    /** Tahy nad místností, dokud v ní zůstávají nezodpovězené zprávy. */
    private function settle(TurnCase $case, TurnWorld $world): void
    {
        // Sestaví se až teď: moduly tahu i model jsou z konfigurace v tu chvíli.
        $turns = $this->container->make(AssistantTurns::class);

        for ($turn = 1; $turns->run($world->companyId, RoomTurnSubject::NAME, $world->room(), $case->mode); $turn++) {
            if ($turn >= self::MAX_TURNS_PER_MESSAGE) {
                throw new RuntimeException(sprintf('Po %d tazích pořád čekají nezodpovězené zprávy.', $turn));
            }
        }
    }
}
