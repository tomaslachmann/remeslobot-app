<?php

namespace App\Domain\Assistant\Fallbacks;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Support\Registry\Named;

/**
 * Modul důvodu zálohy ({@see FallbackReason}) v podsložce `Fallbacks/<Důvod>`, registrovaný pod
 * {@see AssistantServiceProvider::FALLBACKS}; jméno modulu je hodnota důvodu. Říká, jak tah
 * zálohou skončí; otázku řemeslníkovi položí jádro vždy stejně.
 */
interface TurnFallback extends Named
{
    public function reason(): FallbackReason;

    /** Skončí tah jako neúspěšný (`failed`), ne jako hotový? */
    public function failed(): bool;

    /** Dostane zákazník od režimu zprávu (šablonu {@see customerTemplate()})? Bez vstupů není komu psát. */
    public function tellsCustomer(): bool;

    /**
     * Jméno šablony zprávy ({@see MessageTemplate::name()}), kterou zákazník dostane, když ji dostane
     * ({@see tellsCustomer()}): šablona předání, nebo potvrzení příjmu v úsporném režimu (#1121).
     */
    public function customerTemplate(): string;

    /**
     * Stačí řemeslníkovi otázka, kterou mu tah už položil a která předání nahrazuje, nebo odkaz
     * `waiting_for` na otázku, která už čeká? Pak záloha předání nepřidá (#345 S3 „otázka z nástroje
     * nahrazuje předání“, #397). Zákazník šablonu dostane dál.
     */
    public function questionSuffices(): bool;
}
