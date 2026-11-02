<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use JsonSerializable;
use stdClass;

/**
 * Model chce zavolat nástroj. Neprovede se, dokud ho volající neověří a nespustí.
 *
 * Vstup drží dvakrát: `$inputJson` přesně tak, jak ho model poslal (v dalším kole jde zpátky
 * beze změny, `{}` zůstane objektem), a `$input` jako pole pro doménu.
 */
final readonly class ToolCall implements JsonSerializable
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

    /**
     * Tvar API poskytovatele, pro záznam volání i k odeslání zpátky.
     *
     * @return array{type: 'tool_use', id: string, name: string, input: stdClass}
     */
    public function toArray(): array
    {
        return ['type' => 'tool_use', 'id' => $this->id, 'name' => $this->name, 'input' => JsonObject::decode($this->inputJson, 'Vstup nástroje')];
    }

    /**
     * @return array{type: 'tool_use', id: string, name: string, input: stdClass}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
