import { dayOf } from '@/time/calendar/dayOf';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordRow } from '../../../records/recordSource';
import type { Job } from './useJob';
import { timedVisitSteps, type TimedStep } from './visitSteps';

const texts = drawerTexts.jobs.detail;

const done = (at: string, label: string, year: number): TimedStep => ({ at, step: { state: 'done', label, note: dayOf(at, year) } });

/**
 * Kroky zakázky od nejstaršího, řazené podle času: návštěvy a proběhlé kroky z dokladů, jen z časů, které server dnes nese:
 * odeslaná nabídka (`quoted_at` zakázky, dokud na ni zákazník čeká) a vystavené faktury (den vystavení z řádku faktury).
 * Krok bez času se nevymýšlí.
 * TODO(#292): nabídka přijatá/odmítnutá a uhrazená faktura (řádek nenese čas), „přečtena“ (server čtení nenese) a čekající
 * kroky návrhu 25b („Souhlas zákaznice · čeká“, „Faktura · po pokládce“; pravidla pro ně nejsou).
 */
export function jobSteps(job: Pick<Job, 'visits' | 'quoted_at'>, invoices: readonly RecordRow[], year: number, onPress: (() => void) | undefined): readonly ChapterStep[] {
  const quoted = job.quoted_at === null ? [] : [done(job.quoted_at, texts.quoteSent, year)];
  const issued = invoices.flatMap(({ date, title }) => (date === null ? [] : [done(date, texts.invoiceIssued(title), year)]));

  return [...timedVisitSteps(job, year, onPress), ...quoted, ...issued].sort((a, b) => Date.parse(a.at) - Date.parse(b.at)).map(({ step }) => step);
}
