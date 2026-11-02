<?php

namespace App\Domain\Ai\Internal\Transport;

use App\Domain\Ai\Internal\JsonObject;
use stdClass;

/**
 * Jedna událost Server-Sent Events: jméno a data.
 */
final readonly class SseEvent
{
    public function __construct(
        public string $event,
        public string $data,
    ) {}

    /**
     * Data jako JSON objekt; vnořené objekty zůstanou objekty, i prázdné.
     */
    public function json(): stdClass
    {
        return JsonObject::decode($this->data, 'Událost streamu');
    }
}
