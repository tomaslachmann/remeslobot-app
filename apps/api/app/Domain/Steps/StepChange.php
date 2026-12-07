<?php

namespace App\Domain\Steps;

/**
 * Co krok „udělal“ změnil bez zprávy a návrhu (CONTEXT: Krok), ať ho aplikace v deníku pojmenuje ze stálé hodnoty:
 * `contact_refused` zákazník Báře zakázal psát, `contact_allowed` jí to zase dovolil (#1038); `busy_time_recorded`,
 * `absence_recorded` Bára zapsala obsazeno či nepřítomnost, `busy_time_cancelled`, `absence_cancelled` je zrušila
 * (#1606; zrušení je druh záznamu kalendáře a `_cancelled`, viz `CancelEntryStep`); `appointment_agreed` Bára zapsala
 * termín domluvený mimo aplikaci (#1598), `appointment_cancelled` zrušila termín zapsaný omylem (#1602); `job_created` Bára
 * z věty řemeslníka založila zakázku (#1573).
 * Nová změna je nová hodnota tady, jádro deníku se podle ní nevětví.
 */
enum StepChange: string
{
    case ContactRefused = 'contact_refused';
    case ContactAllowed = 'contact_allowed';
    case BusyTimeRecorded = 'busy_time_recorded';
    case AbsenceRecorded = 'absence_recorded';
    case BusyTimeCancelled = 'busy_time_cancelled';
    case AbsenceCancelled = 'absence_cancelled';
    case AppointmentAgreed = 'appointment_agreed';
    case AppointmentCancelled = 'appointment_cancelled';
    case JobCreated = 'job_created';
}
