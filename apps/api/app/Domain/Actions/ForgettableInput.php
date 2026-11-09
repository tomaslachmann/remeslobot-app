<?php

namespace App\Domain\Actions;

/**
 * Značka akce, jejíž vstup v záznamu příkazu jde později vyprázdnit ({@see InvocationInput}):
 * nese text, který se má dát skutečně zapomenout (paměť, #284). Bez značky vstup žádný modul
 * nevyprázdní. Nositele schvaluje review: seznam hlídá `ForgettableInputTest`.
 */
interface ForgettableInput {}
