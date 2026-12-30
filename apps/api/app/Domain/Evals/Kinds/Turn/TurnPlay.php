<?php

namespace App\Domain\Evals\Kinds\Turn;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Kinds\Turn\Background\BackgroundWork;
use App\Domain\Evals\Kinds\Turn\Customer\SimulatedCustomer;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use App\Domain\Quarantine\ModelQuarantine;
use App\Domain\Sms\Usage\SmsParts;
use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Throwable;

/**
 * Jeden běh případu `turn`: nová firma se seedem, tahy parťáka nad subjektem, který seed otevřel
 * (místnost zákazníka, rozhovor řemeslníka; {@see TurnWorld::subject()}), tak, jak je pouští job (`AssistantTurns::run`, dokud zůstávají nezodpovězené zprávy), a se simulovaným
 * zákazníkem další kola. Pak trajektorie z odpovědí modelu v tazích a kontroly koncového stavu.
 *
 * Tahy běží synchronně v procesu evalu; spouštěč tahů z logu událostí ani fronta se nepoužijí
 * (příkaz pouští joby do prázdné fronty). Po tazích eval hned udělá i práci na pozadí
 * ({@see BackgroundWork}: konzumenti událostí, odeslání zpráv neodesílajícím kanálem), i když
 * běh spadne, takže po něm nezůstane nic k odeslání ani ke zpracování.
 *
 * Běh, ve kterém neproběhl ani jeden tah (model se v tahu nezavolal), neprojde: nic by neměřil.
 */
final readonly class TurnPlay
{
    /** Nejvýš tolik tahů na jednu zprávu zákazníka, pak je běh chyba (pojistka proti zacyklení). */
    private const int MAX_TURNS_PER_MESSAGE = 5;

    public function __construct(
        private Container $container,
        private TurnWorlds $worlds,
        private SimulatedCustomer $customer,
        private BackgroundWork $background,
    ) {}

    public function assertSupported(TurnCase $case): void
    {
        UnsupportedModeSettings::assertEval(
            "Režim {$case->mode->value}",
            fn () => $this->container->make(TurnModes::class)->assertModeSupported($case->mode),
        );
        if ($case->customer !== null) {
            $this->customer->assertSupported();
            // Hraná zpráva zákazníka jde karanténou ({@see TurnWorld::receiveFromCustomer()}).
            UnsupportedModeSettings::assertEval(
                'Karanténa',
                fn () => $this->container->make(ModelQuarantine::class)->assertSupported(),
                'Nastav AI_QUARANTINE_MODEL, AI_QUARANTINE_THINKING nebo AI_QUARANTINE_EFFORT, nebo vyber kompatibilní model přes --model.',
            );
        }
        foreach ($case->outcome as $check) {
            $check->assertSupported();
        }
    }

    public function run(TurnCase $case, CallLedger $calls): RunResult
    {
        $this->background->prepare();
        $world = $this->worlds->create($case->company);

        try {
            return $this->play($case, $world, $calls);
        } catch (Throwable $e) {
            // Ani přerušený běh (rozpočet, chyba modelu) nenechá zprávu ve frontě ani událost pro `events:work`.
            try {
                $this->background->cleanUp($world);
            } catch (Throwable $cleanup) {
                report($cleanup);
            }

            throw $e;
        }
    }

    private function play(TurnCase $case, TurnWorld $world, CallLedger $calls): RunResult
    {
        foreach ($case->fixtures as $seed) {
            $seed($world);
        }
        $this->settle($case, $world);
        $customerMessages = $case->customer === null ? 0 : $this->converse($case, $world);

        $turns = $calls->replies(Prompt::PURPOSE_TURN);
        $toolCalls = array_merge(...array_map(fn (Reply $reply) => $reply->toolCalls(), $turns));
        $failures = $turns === [] ? ['neproběhl žádný tah parťáka (přišly zprávy kanálem režimu?)'] : [];
        array_push($failures, ...$case->trajectory->failures($toolCalls, $world->seeds));
        foreach ($case->outcome as $check) {
            array_push($failures, ...$check->run($world));
        }

        $last = $world->lastOutbound()['body'] ?? null;

        // Délka poslední zprávy zákazníkovi a kolik částí by měla jako SMS jsou měření, ne podmínka (#1036, cena podle délky #1035).
        return new RunResult($failures, [
            'tools_called' => array_map(fn (ToolCall $call) => $call->name, $toolCalls),
            'check_findings' => $this->checkFindings($calls),
            'customer_messages' => $customerMessages,
            'last_message' => $last,
            'last_message_characters' => $last === null ? null : mb_strlen($last),
            'last_message_sms_parts' => $last === null ? null : SmsParts::count($last),
        ]);
    }

    /**
     * Co našly kontroly textu ({@see ClaimCheck}), každé volání zvlášť: nález u běhu, který měl projít, je falešné zamítnutí.
     *
     * @return list<string>
     */
    private function checkFindings(CallLedger $calls): array
    {
        $checks = array_merge(...array_map($calls->replies(...), $this->container->make(CheckKinds::class)->names()));

        return array_merge(...array_map(ClaimCheck::findingsIn(...), $checks));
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

    /** Tahy nad subjektem, dokud v něm zůstávají nezodpovězené zprávy, a po nich práce na pozadí. */
    private function settle(TurnCase $case, TurnWorld $world): void
    {
        // Sestaví se až teď: moduly tahu i model jsou z konfigurace v tu chvíli.
        $turns = $this->container->make(AssistantTurns::class);
        $subject = $world->subject();

        for ($turn = 1; $turns->run($world->companyId, $subject->type(), $subject->id(), $case->mode); $turn++) {
            if ($turn >= self::MAX_TURNS_PER_MESSAGE) {
                throw new RuntimeException(sprintf('Po %d tazích pořád čekají nezodpovězené zprávy.', $turn));
            }
        }
        $this->background->settle($world);
    }
}
