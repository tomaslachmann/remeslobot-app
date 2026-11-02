<?php

namespace App\Domain\Steps;

/**
 * Druh kroku v deníku (CONTEXT: Krok): parťák něco udělal, navrhl, nebo zahodil.
 */
enum StepKind: string
{
    case Did = 'did';
    case Proposed = 'proposed';
    case Discarded = 'discarded';
}
