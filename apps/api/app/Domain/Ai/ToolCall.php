<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use stdClass;

/**
 * Model chce zavolat nástroj. Neprovede se, dokud ho volající neověří a nespustí.
 *
 * Vstup drží dvakrát: `$inputJson` jako surový JSON od modelu (v dalším kole jde zpátky,
 * `{}` zůstane objektem) a `$input` jako pole pro doménu. `$id` vydal poskytovatel a slouží jen
 * k párování výsledku s voláním; klíčem idempotence není.
 */
final readonly class ToolCall implements Block
{
    /** @var array<string, mixed> vstup pro doménu; prázdný objekt je tu prázdné pole */
    public array $input;

    /**
     * @param  string  $inputJson  vstup od modelu (JSON objekt)
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $inputJson,
    ) {
        JsonObject::decode($inputJson, 'Vstup nástroje');

        /** @var array<string, mixed> $input */
        $input = json_decode($inputJson, true, flags: JSON_THROW_ON_ERROR);
        $this->input = $input;
    }

    public static function kind(): string
    {
        return 'tool_call';
    }

    public function toCanonical(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'input' => JsonObject::decode($this->inputJson, 'Vstup nástroje')];
    }

    public static function fromCanonical(stdClass $block): static
    {
        return new self(
            JsonFields::string($block, 'id'),
            JsonFields::string($block, 'name'),
            JsonObject::encode(JsonFields::object($block, 'input')),
        );
    }
}
