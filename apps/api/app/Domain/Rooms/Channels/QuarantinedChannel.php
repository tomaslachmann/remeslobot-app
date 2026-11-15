<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Quarantine\Quarantine;

/**
 * Kanál, jehož příchozí zpráva projde před tahem karanténou ({@see Quarantine}, návrh §5): mail,
 * SMS a sdílení. Výloha a telefon ne, tam by čekání na další volání modelu zdrželo odpověď
 * (ADR 0041); chrání je allowlist nástrojů a kontrola tvrzení. Kanál to o sobě říká tím, že
 * rozhraní implementuje; jádro místností se podle jména kanálu nevětví.
 */
interface QuarantinedChannel extends Channel {}
