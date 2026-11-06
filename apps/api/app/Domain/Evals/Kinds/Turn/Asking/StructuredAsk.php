<?php

namespace App\Domain\Evals\Kinds\Turn\Asking;

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Container\Container;

/**
 * Otázka na model přes port s odpovědí podle schématu: simulovaný zákazník i soudce. Data jdou
 * modelu jako JSON v první zprávě (data, ne pokyny), odpověď je JSON objekt ověřený schématem
 * v portu. Volá se za firmu běhu, takže je ve stejném záznamu volání a v ceně běhu.
 */
final readonly class StructuredAsk
{
    private const Thinking THINKING = Thinking::Minimal;

    public function __construct(private Container $container) {}

    public function assertSupported(string $mode): void
    {
        UnsupportedModeSettings::assertEval(
            $mode,
            fn () => $this->container->make(Model::class)->assertSupports(self::THINKING),
            'Sniž AI_EFFORT nebo vyřaď případ (--case, v CI cases).',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function ask(TurnWorld $world, string $system, array $data, OutputSchema $schema): array
    {
        $prompt = new Prompt(
            system: $system,
            messages: [Message::user(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))],
            purpose: Prompt::PURPOSE_EVAL,
            outputSchema: $schema,
            thinking: self::THINKING,
        );

        // Port se sestaví až teď: model je z konfigurace (`--model`) v tu chvíli.
        return $this->answer($world, $this->container->make(Model::class), $prompt);
    }

    /**
     * Odpověď modelu `$model` na hotový prompt se schématem.
     *
     * @return array<string, mixed>
     */
    public function answer(TurnWorld $world, Model $model, Prompt $prompt): array
    {
        $reply = CompanyContext::actingFor($world->companyId, fn () => $model->reply($prompt));

        return $reply->outputObject();
    }
}
