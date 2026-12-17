<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Persona firmy s oslovením z případu `change_sentence`; aplikace ho čte z členství, případ ho pro vyhodnocení věty určí napevno (#1646).
 */
final readonly class FixedAddressPersonas implements AssistantPersonas
{
    public function __construct(private AssistantPersonas $personas, private TradesmanAddress $address) {}

    public function of(string $companyId): AssistantPersona
    {
        $persona = $this->personas->of($companyId);

        return new AssistantPersona($persona->name, $persona->gender, $this->address);
    }
}
