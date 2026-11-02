<?php

namespace App\Domain\Ai;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;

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
        if (! json_validate($json) || ! json_decode($json) instanceof stdClass) {
            throw new InvalidArgumentException('Blok odpovědi musí být JSON objekt.');
        }
    }

    /**
     * Blok jako pole; vnořené objekty zůstanou objekty, takže se zakódují stejně, jak přišly.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        /** @var stdClass $block */
        $block = json_decode($this->json, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> */
        return (array) $block;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
