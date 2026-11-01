<?php

namespace App\Support\Time;

/**
 * Který výskyt místního času vzít, když se na podzim hodina opakuje.
 */
enum Occurrence
{
    case First;
    case Last;
}
