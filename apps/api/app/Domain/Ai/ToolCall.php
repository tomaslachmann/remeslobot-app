<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use App\Support\Database\Jsonb;
use App\Support\Database\NulInJsonb;
use stdClass;

/**
 * Model chce zavolat nástroj. Neprovede se, dokud ho volající neověří a nespustí.
 *
 * Vstup drží dvakrát: `$inputJson` jako kanonický JSON od modelu (v dalším kole jde zpátky,
 * `{}` zůstane objektem) a `$input` jako pole pro doménu. `$id` vydal poskytovatel a slouží jen
 * k párování výsledku s voláním; klíčem idempotence není.
 */
final readonly class ToolCall implements Block
{
    public string $inputJson;

    public bool $inputRejected;

    /** @var array<string, mixed> vstup pro doménu; prázdný objekt je tu prázdné pole */
    public array $input;

    /**
     * @param  string  $inputJson  vstup od modelu (JSON objekt), při odmítnutí prázdný
     * @param  bool  $inputRejected  port zahodil neuložitelný vstup, volání se nesmí provést
     */
    public function __construct(
        public string $id,
        public string $name,
        string $inputJson,
        bool $inputRejected = false,
    ) {
        $input = JsonObject::decodeAssociative($inputJson, 'Vstup nástroje', $canonical);

        try {
            Jsonb::encode($input);
        } catch (NulInJsonb) {
            $inputRejected = true;
        }

        $this->inputRejected = $inputRejected;
        $this->input = $inputRejected ? [] : $input;
        $this->inputJson = $inputRejected ? '{}' : $canonical;
    }

    public static function kind(): string
    {
        return 'tool_call';
    }

    public function toCanonical(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // Starší čtečka null odmítne, místo aby volání obnovila s prázdným vstupem.
            'input' => $this->inputRejected ? null : JsonObject::decode($this->inputJson, 'Vstup nástroje'),
        ];
    }

    public static function fromCanonical(stdClass $block): static
    {
        $inputRejected = property_exists($block, 'input') && $block->input === null;

        return new self(
            JsonFields::string($block, 'id'),
            JsonFields::string($block, 'name'),
            $inputRejected ? '{}' : JsonObject::encode(JsonFields::object($block, 'input')),
            $inputRejected,
        );
    }
}
