<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Targets\Effect;

/**
 * Značka oblasti ({@see ActionArea::markers()}), jejíž akce nic neposílají ({@see Effect::Internal}: podržení termínu,
 * vystavení faktury). Zákaz zahajovat zprávy se jich netýká, takže povolení oblasti něco pustí, i když se s ním kříží.
 * Že ji nese právě značka takových akcí, hlídá architektonický test.
 */
interface ActsInternally {}
