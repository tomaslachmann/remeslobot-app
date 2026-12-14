<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;

/**
 * Odložený příkaz v obsahu schválení ({@see ApprovalType}, `{"command": {"type": …, "input": {…}}}`): jeho tvar pro
 * kontrakt i validaci a jeho přísné čtení z uloženého obsahu pro druh schválení. Vynucená odpověď zákazníkovi
 * (`ForcedAnswer`) čte z obsahu jen jméno příkazu, záměrně volně: nečitelný příkaz je karta, na kterou zákazník čeká.
 */
final class ApprovalCall
{
    private const string CODE = 'invalid_payload';

    /**
     * Tvar příkazu v obsahu; vstup je objekt, Eloquent ale čte prázdný vstup jako pole a API ho serializuje jako [].
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    public static function shape(mixed $object): array
    {
        return PayloadSchema::object([
            'type' => PayloadSchema::TEXT,
            'input' => ['anyOf' => [$object, ['type' => 'array', 'const' => []]]],
        ]);
    }

    /**
     * Příkaz z obsahu karty.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public static function of(array $payload): CommandCall
    {
        $command = PayloadFields::object($payload, 'command', self::CODE);
        PayloadSchema::only($command, self::shape(['type' => 'object']), self::CODE);

        return new CommandCall(PayloadFields::text($command, 'type', self::CODE), PayloadFields::object($command, 'input', self::CODE));
    }
}
