<?php

namespace App\Domain\People\Names;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Thinking;
use App\Domain\People\PersonKind;
use Illuminate\Contracts\Container\Container;

/**
 * Otázka na model: jak se o člověku se jménem `$displayName` mluví (ADR 0041). Jde jen přes port,
 * jméno je v první zprávě jako data a odpověď je JSON podle schématu. Který model odpovídá, je
 * v konfiguraci (`ai.model`, Haiku), na rozdíl od tahu řemeslníka a zákazníka, který jede na Sonnetu (`ai.modes`). Volá se za firmu
 * z `CompanyContext::actingFor()`, záznam volání a útrata jsou její.
 */
final readonly class PersonNameAsk
{
    public const string PURPOSE = 'person_name_forms';

    private const Thinking THINKING = Thinking::Off;

    private const Effort EFFORT = Effort::Low;

    private const string SCHEMA_NAME = 'person_name_forms';

    /** Šest krátkých řetězců a rod; víc nikdy nepotřebuje. */
    private const int MAX_TOKENS = 400;

    public function __construct(private Container $container) {}

    /** @throws ModelFailed */
    public function assertSupported(): void
    {
        $this->container->make(Model::class)->assertSupports(self::THINKING, self::EFFORT);
    }

    /**
     * Tvary jména i s rodem (jeden dotaz pro obojí), nebo `null`, když model odpověděl mimo tvar.
     *
     * @throws ModelFailed
     */
    public function ask(string $displayName, PersonKind $kind): ?NameForms
    {
        $prompt = new Prompt(
            system: (string) file_get_contents(__DIR__.'/instructions.md'),
            messages: [Message::user(json_encode(['name' => $displayName, 'kind' => $kind->value], StrictSchema::JSON_FLAGS))],
            purpose: self::PURPOSE,
            maxTokens: self::MAX_TOKENS,
            outputSchema: new OutputSchema(self::SCHEMA_NAME, json_encode(StrictSchema::object(NameForms::personProperties()), StrictSchema::JSON_FLAGS)),
            effort: self::EFFORT,
            thinking: self::THINKING,
        );
        // Port se sestaví až teď: model je z konfigurace (`--model` eval sady) v tu chvíli.
        $answer = json_decode($this->container->make(Model::class)->reply($prompt)->text(), true);

        return is_array($answer) ? NameForms::fromModel($answer) : null;
    }
}
