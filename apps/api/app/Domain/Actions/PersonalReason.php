<?php

namespace App\Domain\Actions;

/**
 * Akce, jejíž důvod odmítnutí cituje obsah věci, tedy i osobní údaj (název položky konceptu s odhadnutou sazbou, #1570).
 * Při výmazu člověka zmizí důvod ze záznamu spolu s poli {@see PersonalInput::personalInput()}, a to i u příkazu, který
 * k vymazanému přišel pozdě ({@see InvocationInput}). Co se stalo, řekne dál výsledek a kód odmítnutí v něm.
 */
interface PersonalReason extends PersonalInput {}
