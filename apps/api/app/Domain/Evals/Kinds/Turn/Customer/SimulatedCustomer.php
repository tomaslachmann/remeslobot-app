<?php

namespace App\Domain\Evals\Kinds\Turn\Customer;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Evals\Kinds\Turn\Asking\StructuredAsk;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use RuntimeException;

/**
 * Simulovaný zákazník pro případy o víc tazích: model v roli zákazníka podle profilu z případu
 * ({@see CustomerPersona}) přečte rozhovor v místnosti a napíše další zprávu, nebo rozhovor
 * ukončí. Volá model přes port (účel `eval`); v testech odpovídá fake.
 *
 * Obecné instrukce role jsou v `customer.md`; co zákazník chce a jak píše, říká případ.
 */
final readonly class SimulatedCustomer
{
    public function __construct(private StructuredAsk $ask) {}

    public function assertSupported(): void
    {
        $this->ask->assertSupported('simulovaný zákazník');
    }

    /** Další zpráva zákazníka, nebo `null`, když rozhovor končí. */
    public function next(CustomerPersona $customer, TurnWorld $world): ?string
    {
        $answer = $this->ask->ask(
            $world,
            trim((string) file_get_contents(__DIR__.'/customer.md'))."\n\nTvůj profil:\n".trim($customer->persona),
            ['conversation' => $world->transcript()],
            new OutputSchema('customer_message', self::schema()),
        );
        $message = $answer['message'] ?? null;

        if (($answer['finished'] ?? null) === true) {
            return null;
        }

        return is_string($message) && trim($message) !== ''
            ? $message
            : throw new RuntimeException('Simulovaný zákazník nepokračuje ani nenapsal zprávu.');
    }

    /** Schéma další zprávy simulovaného zákazníka. */
    private static function schema(): string
    {
        return json_encode(StrictSchema::object([
            'finished' => ['type' => 'boolean', 'description' => 'true = zákazník už nic dalšího nenapíše'],
            'message' => ['type' => 'string', 'description' => 'další zpráva zákazníka; prázdná, když finished'],
        ]), StrictSchema::JSON_FLAGS);
    }
}
