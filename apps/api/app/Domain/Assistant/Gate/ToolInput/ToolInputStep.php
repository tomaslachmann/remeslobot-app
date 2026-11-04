<?php

namespace App\Domain\Assistant\Gate\ToolInput;

use App\Domain\Ai\SchemaValidator;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;

/**
 * Krok brány podle vstupu (#345, návrh §1.7): vstup nástroje, který není strict, ověří validátor
 * portu ({@see SchemaValidator}; strict vstup ověřil port už v odpovědi). Neplatný vstup se
 * neprovede ani nenavrhne, model dostane porušení jako chybu nástroje a může volání opravit.
 *
 * Je hned za allowlistem režimu (review #373 L3): nástroj, který režim nemá, dostane „tu ho
 * nemáš“, ne radu opravit vstup, a model se nedozví jeho schéma. Před rozsahem zákazníka: ten
 * čte zákazníka z argumentů volání, které už musí odpovídat schématu. Pořadí drží
 * `GateStepOrderTest` a `ToolInputValidationTest`.
 */
final readonly class ToolInputStep implements GateStep
{
    public const string INVALID_INPUT = 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu:';

    public function name(): string
    {
        return 'tool_input';
    }

    public function decide(GateCall $call): StepVerdict
    {
        $definition = $call->tool()->definition();
        $violations = $definition->strict ? [] : SchemaValidator::violations($definition->parametersSchema, $call->call->inputJson);

        return $violations === [] ? StepVerdict::pass() : StepVerdict::reject(self::INVALID_INPUT.' '.implode('; ', $violations));
    }
}
