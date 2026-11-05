<?php

namespace App\Domain\Evals\Kinds\Turn\Asking;

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Thinking;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Container\Container;
use JsonException;
use RuntimeException;

/**
 * Otázka na model přes port s odpovědí podle schématu: simulovaný zákazník i soudce. Data jdou
 * modelu jako JSON v první zprávě (data, ne pokyny), odpověď je JSON objekt ověřený schématem
 * v portu. Volá se za firmu běhu, takže je ve stejném záznamu volání a v ceně běhu.
 */
final readonly class StructuredAsk
{
    public function __construct(private Container $container) {}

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
            thinking: Thinking::Minimal,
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
        $schema = $prompt->outputSchema->name ?? 'modelu';

        try {
            $answer = json_decode($reply->text(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Odpověď {$schema} není JSON.", previous: $e);
        }

        if (! is_array($answer) || array_is_list($answer)) {
            throw new RuntimeException("Odpověď {$schema} není objekt.");
        }

        /** @var array<string, mixed> $answer */
        return $answer;
    }
}
