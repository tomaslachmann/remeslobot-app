<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use stdClass;

/**
 * Blok odpovědi, kterému doména nerozumí (přemýšlení modelu, nový typ bloku). Je ve tvaru API
 * poskytovatele, jediná taková část záznamu volání. Překladač ho do dalšího volání vrátí přesně
 * tak, jak přišel, ale jen při shodě formátu API i modelu; jinak ho vynechá (jiný model by ho
 * odmítl). Drží surový JSON, takže prázdný objekt `{}` zůstane objektem.
 */
final readonly class OpaqueBlock implements Block
{
    /**
     * @param  string  $json  blok ve tvaru API poskytovatele (JSON objekt)
     * @param  string  $format  formát API, ze kterého blok přišel (`anthropic-messages`, `openai-responses`)
     * @param  string  $model  model, který blok vytvořil
     */
    public function __construct(
        public string $json,
        public string $format,
        public string $model,
    ) {
        JsonObject::decode($json, 'Blok odpovědi');
    }

    /**
     * Patří blok k tomuto formátu a modelu? Jen pak se smí poslat zpátky.
     */
    public function belongsTo(string $format, string $model): bool
    {
        return $this->format === $format && $this->model === $model;
    }

    public static function kind(): string
    {
        return 'opaque';
    }

    public function toCanonical(): array
    {
        return ['format' => $this->format, 'model' => $this->model, 'data' => JsonObject::decode($this->json, 'Blok odpovědi')];
    }

    public static function fromCanonical(stdClass $block): static
    {
        return new self(
            JsonObject::encode(JsonFields::object($block, 'data')),
            JsonFields::string($block, 'format'),
            JsonFields::string($block, 'model'),
        );
    }
}
