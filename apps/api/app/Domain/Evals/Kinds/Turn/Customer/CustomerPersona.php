<?php

namespace App\Domain\Evals\Kinds\Turn\Customer;

use App\Domain\Evals\Cases\Shape;

/**
 * Profil simulovaného zákazníka z případu (`customer`): kdo je, co chce a jak píše, a kolik
 * dalších zpráv smí napsat po první (ta je v `fixtures.messages`).
 */
final readonly class CustomerPersona
{
    /** Výchozí počet dalších zpráv zákazníka (moje rozhodnutí: krátké rozhovory, nízká cena). */
    public const int DEFAULT_MESSAGES = 3;

    public function __construct(
        public string $persona,
        public int $maxMessages = self::DEFAULT_MESSAGES,
    ) {}

    public static function fromValue(mixed $value): self
    {
        $data = Shape::map($value, 'customer', ['persona', 'max_messages']);

        return new self(
            Shape::string($data['persona'] ?? null, 'customer.persona'),
            (int) Shape::int($data['max_messages'] ?? null, 'customer.max_messages', 1, self::DEFAULT_MESSAGES),
        );
    }
}
