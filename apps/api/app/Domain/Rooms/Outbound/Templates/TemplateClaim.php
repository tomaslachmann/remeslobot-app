<?php

namespace App\Domain\Rooms\Outbound\Templates;

/**
 * Tvrzení pro šablonu zprávy (CONTEXT: Tvrzení, Šablona zprávy): typovaná hodnota z ověřitelného
 * záznamu (čas termínu, částka dokladu), kterou kód dosadí do pevného textu. Skládá ji kód ze
 * záznamu, ne z textu: konstruktor nebere volný text (hlídá `OutboundBoundaryTest`), takže se do
 * šablony nedostane výstup modelu (invariant odchozí zprávy, návrh §1.3, ADR 0041).
 */
interface TemplateClaim {}
