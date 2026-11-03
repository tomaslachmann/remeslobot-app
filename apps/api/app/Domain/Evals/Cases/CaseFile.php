<?php

namespace App\Domain\Evals\Cases;

use InvalidArgumentException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Načtený soubor eval případu: data jako pole pro kontroly a jako objekty (`raw`) pro části,
 * které jdou modelu jako JSON (schémata), kde `{}` musí zůstat objektem.
 */
final readonly class CaseFile
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(
        public string $path,
        public stdClass $raw,
        public array $data,
    ) {}

    public static function read(string $path): self
    {
        $raw = Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP);

        if (! $raw instanceof stdClass) {
            throw new InvalidArgumentException('Případ musí být YAML objekt.');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return new self($path, $raw, $data);
    }

    public function id(): string
    {
        return Shape::string($this->data['id'] ?? null, 'id');
    }

    public function description(): string
    {
        return trim(Shape::optionalString($this->data['description'] ?? null, 'description'));
    }

    /**
     * Klíče, které případ smí mít: společné (`id`, `kind`, `description`) a ty, které zná druh.
     *
     * @param  list<string>  $kindKeys
     */
    public function assertKeys(array $kindKeys): void
    {
        Shape::map($this->data, 'případ', ['id', 'kind', 'description', ...$kindKeys]);
    }
}
