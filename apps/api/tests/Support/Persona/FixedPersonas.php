<?php

namespace Tests\Support\Persona;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;

/** Persona parťáka pro test: každá firma má tutéž, kterou test zvolil. */
final readonly class FixedPersonas implements AssistantPersonas
{
    public function __construct(private AssistantPersona $persona) {}

    /** Nastaví personu `$persona` všem firmám v kontejneru testu. */
    public static function use(AssistantPersona $persona): void
    {
        app()->instance(AssistantPersonas::class, new self($persona));
    }

    public function of(string $companyId): AssistantPersona
    {
        return $this->persona;
    }
}
