<?php

namespace App\Domain\Actions;

/**
 * Značka akce, u které jde vyprázdnit vstup jednoho konkrétního záznamu příkazu
 * ({@see InvocationInput::clearRecord()}): akce nese text ke skutečnému zapomenutí jen někdy
 * (založení návrhu s poznámkou od zákazníka, #907), takže vstupy jejích ostatních záznamů musí
 * zůstat. Užší než {@see ForgettableInput}, která s jedním záznamem vyprázdní i všechny odmítnuté
 * pokusy téhož typu. Nositele schvaluje review: seznam hlídá `ForgettableInputTest`.
 */
interface ForgettableRecordInput {}
