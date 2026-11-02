<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use JsonSerializable;

/**
 * Blok odpovědi, kterému doména nerozumí (přemýšlení modelu, nový typ bloku). Při dalším
 * volání se musí poslat zpátky přesně tak, jak přišel, jinak ho poskytovatel odmítne.
 * Proto drží surový JSON: prázdný objekt `{}` zůstane objektem, ne prázdným polem.
 */
final readonly class OpaqueBlock implements JsonSerializable
{
    /**
     * @param  string  $json  blok ve tvaru API poskytovatele (JSON objekt)
     */
    public function __construct(public string $json)
    {
        JsonObject::decode($json, 'Blok odpovědi');
    }

    /**
     * Blok jako pole; vnořené objekty zůstanou objekty, takže se zakódují stejně, jak přišly.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        /** @var array<string, mixed> */
        return (array) JsonObject::decode($this->json, 'Blok odpovědi');
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
