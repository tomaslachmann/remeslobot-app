import { dayOf } from '@/time/calendar/dayOf';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordRow } from '../../../records/recordSource';
import type { Job } from './useJob';
import { timedVisitSteps, type TimedStep } from './visitSteps';

const texts = drawerTexts.jobs.detail;

/** Stav stažené nabídky v řádku výpisu; kroky zakázky ukazují jen platnou nabídku, stažené zůstávají jen v oddílu Doklady (rozhodnutí zakladatele). */
const WITHDRAWN = 'withdrawn';

const done = (at: string | null | undefined, label: string, year: number): TimedStep[] =>
  at == null ? [] : [{ at, step: { state: 'done', label, note: dayOf(at, year) } }];

/**
 * Kroky zakázky od nejstaršího, řazené podle času: návštěvy a proběhlé kroky z dokladů, jen z časů, které server dnes nese:
 * odeslání a odpověď u zobrazené verze nabídky, vystavení a doplacení faktury.
 * Stažená nabídka krok nemá. Krok bez času se nevymýšlí.
 * Řádky dokladů jsou jen načtené stránky výpisu (po 20): zakázka s víc doklady ukáže v krocích nejnovější, další přibudou, až se
 * načtou tlačítkem „Další“ pod řádky.
 * TODO(#292): „přečtena“ (server čtení nenese) a čekající
 * kroky návrhu 25b („Souhlas zákaznice · čeká“, „Faktura · po pokládce“; pravidla pro ně nejsou).
 */
export function jobSteps(job: Pick<Job, 'visits'>, documents: { quotes: readonly RecordRow[]; invoices: readonly RecordRow[] }, year: number, onPress: (() => void) | undefined): readonly ChapterStep[] {
  const quotes = documents.quotes.flatMap(({ document, status }) => {
    if (status === WITHDRAWN) return [];

    return [
      ...done(document?.sent_at, texts.quoteSent, year),
      ...done(document?.accepted_at, texts.quoteAccepted, year),
      ...done(document?.declined_at, texts.quoteDeclined, year),
    ];
  });
  const invoices = documents.invoices.flatMap(({ date, title, document }) => [
    ...done(date, texts.invoiceIssued(title), year),
    ...done(document?.paid_at, texts.invoicePaid(title), year),
  ]);

  return [...timedVisitSteps(job, year, onPress), ...quotes, ...invoices].sort((a, b) => Date.parse(a.at) - Date.parse(b.at)).map(({ step }) => step);
}
