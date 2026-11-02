<?php

namespace App\Domain\Calendar;

/** Druh termínu dle doménového slovníku; sdílí ho i agregát termínů (#27). */
enum AppointmentKind: string
{
    case Survey = 'survey';
    case Work = 'work';
}
