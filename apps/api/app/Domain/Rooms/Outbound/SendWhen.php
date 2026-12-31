<?php

namespace App\Domain\Rooms\Outbound;

/** Kdy má zpráva zákazníkovi odejít podle toho, kdo ji posílá; skutečný čas z toho počítá {@see SendTime}. */
enum SendWhen: string
{
    /** Nikdo čas neřekl: rozhodne, kdo zprávu začal a kdo ji pustil. */
    case ByRules = 'by_rules';

    /** Člen řekl „hned“: na dobu zpráv nečeká ani zpráva, kterou Bára zahájila sama (#2550). */
    case Now = 'now';

    /** Člen odeslání odložil na začátek doby zpráv (#465). */
    case WindowOpens = 'window_opens';
}
