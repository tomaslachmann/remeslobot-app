<?php

namespace App\Domain\Steps;

/**
 * Co krok „udělal“ změnil bez zprávy a návrhu (CONTEXT: Krok), ať ho aplikace v deníku pojmenuje ze stálé hodnoty:
 * `contact_refused` zákazník Báře zakázal psát, `contact_allowed` jí to zase dovolil (#1038); `busy_time_recorded`,
 * `absence_recorded` Bára zapsala obsazeno či nepřítomnost, `busy_time_cancelled`, `absence_cancelled` je zrušila
 * (#1606; zrušení je druh záznamu kalendáře a `_cancelled`, viz `CancelEntryStep`); `appointment_agreed` Bára zapsala
 * termín domluvený mimo aplikaci (#1598), `appointment_cancelled` zrušila termín zapsaný omylem (#1602); `person_recorded` Bára
 * z věty řemeslníka zapsala nového člověka, `person_contact_added` člověku přidala nebo potvrdila kontakt (#1563), `person_contact_removed` mu kontakt odebrala (#1566);
 * `job_created` Bára z věty řemeslníka založila zakázku (#1573), `document_draft_discarded` zahodila koncept faktury nebo dobropisu (#1514);
 * `job_status_changed` změnila z věty řemeslníka stav zakázky, i vrácení omylu (#1574);
 * `job_renamed` Bára z věty řemeslníka přejmenovala zakázku, `job_site_set` uložila nebo potvrdila její adresu (#1575).
 * `job_contact_added` Bára z věty řemeslníka přidala zakázce kontaktní osobu (#1567).
 * `appointment_moved` Bára zapsala přesun termínu domluvený mimo aplikaci; krok nese nový čas (`period`) i původní (`previous_period`) (#1913).
 * `notebook_entry_added` Bára zapsala záznam do Zápisníku, `notebook_entry_done` ho odškrtla, `notebook_entry_reopened` vrátila
 * mezi otevřené, `notebook_entry_cancelled` zrušila (#299).
 * Náklady (#1546, krok nese `cost_id` a částku po změně): `cost_recorded` Bára zapsala náklad z věty nebo účtenku z fotky,
 * `cost_receipt_attached` doložila účtenku k nákladu, `cost_receipt_detached` ji od nákladu odpojila, `cost_clarified`
 * doplnila nejasné údaje, `cost_corrected` opravila jisté údaje (i částku podle účtenky), `cost_cancelled` náklad
 * zrušila a `cost_restored` ho obnovila.
 * `access_revoked` Bára na pokyn řemeslníka vypnula přístup; krok nese druh přístupu (`access`) (#1634).
 * `data_exported` Bára připravila export dat firmy ke stažení; krok nese `export_id` (#71).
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
    case PersonRecorded = 'person_recorded';
    case PersonContactAdded = 'person_contact_added';
    case PersonContactRemoved = 'person_contact_removed';
    case JobCreated = 'job_created';
    case DocumentDraftDiscarded = 'document_draft_discarded';
    case JobRenamed = 'job_renamed';
    case JobSiteSet = 'job_site_set';
    case JobStatusChanged = 'job_status_changed';
    case JobContactAdded = 'job_contact_added';
    case AppointmentMoved = 'appointment_moved';
    case NotebookEntryAdded = 'notebook_entry_added';
    case NotebookEntryDone = 'notebook_entry_done';
    case NotebookEntryReopened = 'notebook_entry_reopened';
    case NotebookEntryCancelled = 'notebook_entry_cancelled';
    case CostRecorded = 'cost_recorded';
    case CostReceiptAttached = 'cost_receipt_attached';
    case CostReceiptDetached = 'cost_receipt_detached';
    case CostClarified = 'cost_clarified';
    case CostCorrected = 'cost_corrected';
    case CostCancelled = 'cost_cancelled';
    case CostRestored = 'cost_restored';
    case AccessRevoked = 'access_revoked';
    case DataExported = 'data_exported';
}
