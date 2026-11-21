<?php

namespace App\Domain\Steps;

/**
 * Co krok „udělal“ změnil bez zprávy, návrhu a příkazu (CONTEXT: Krok), ať ho aplikace v deníku pojmenuje
 * ze stálé hodnoty: `contact_refused` zákazník Báře zakázal psát, `contact_allowed` jí to zase dovolil (#1038).
 * Nová změna je nová hodnota tady, jádro deníku se podle ní nevětví.
 */
enum StepChange: string
{
    case ContactRefused = 'contact_refused';
    case ContactAllowed = 'contact_allowed';
}
