<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use App\Support\Database\Jsonb;
use App\Support\Database\NulInJsonb;
use InvalidArgumentException;
use JsonException;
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
        try {
            $input = json_decode($inputJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Vstup nástroje není platný JSON.', previous: $e);
        }
        if (! is_array($input) || ! str_starts_with(ltrim($inputJson), '{')) {
            throw new InvalidArgumentException('Vstup nástroje musí být JSON objekt.');
        }

        // Asociativní dekódování umí i klíč začínající NUL, který stdClass odmítá.
        try {
            Jsonb::encode($input);
        } catch (NulInJsonb) {
            $inputRejected = true;
        }

        /** @var array<string, mixed> $input */
        $this->inputRejected = $inputRejected;
        $this->input = $inputRejected ? [] : $input;
        $this->inputJson = $inputRejected ? '{}' : JsonObject::encode(JsonObject::decode($inputJson, 'Vstup nástroje'));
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
