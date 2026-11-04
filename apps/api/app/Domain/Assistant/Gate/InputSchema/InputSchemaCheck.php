<?php

namespace App\Domain\Assistant\Gate\InputSchema;

use App\Domain\Ai\SchemaValidator;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Kontrola brány podle vstupu (#345, návrh §1.7): vstup nástroje, který není strict, ověří validátor
 * portu ({@see SchemaValidator}; strict vstup ověřil port už v odpovědi). Neplatný vstup se
 * neprovede ani nenavrhne, model dostane porušení jako chybu nástroje a může volání opravit.
 *
 * Ptá se až po allowlistu režimu (review #373 L3): nástroj, který režim nemá, dostane „tu ho
 * nemáš“, ne radu opravit vstup, a model se nedozví jeho schéma.
 */
final class InputSchemaCheck
{
    public const string INVALID_INPUT = 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu:';

    /** Porušení schématu ve vstupu nestrict nástroje jako důvod pro model, nebo `null`. */
    public static function violation(TurnTool $tool, ToolCall $call): ?string
    {
        $definition = $tool->definition();
        $violations = $definition->strict ? [] : SchemaValidator::violations($definition->parametersSchema, $call->inputJson);

        return $violations === [] ? null : self::INVALID_INPUT.' '.implode('; ', $violations);
    }
}
