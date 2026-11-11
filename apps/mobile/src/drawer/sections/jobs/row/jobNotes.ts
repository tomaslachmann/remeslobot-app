// TODO(#889): kalendářní pomůcky do sdíleného modulu mimo rozhovor.
import { calendarDay, clockOf, dateOf, daysBetween, shortDate, weekdayShort } from '@/conversation/blocks/calendar/calendarDates';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordRow } from '../../../records/recordSource';
import { dayOf } from '../detail/jobDates';

type Progress = NonNullable<NonNullable<RecordRow['job']>['progress']>;

const texts = drawerTexts.jobs;

/**
 * Průběh rozdělané práce po částech („2. den ze 3“, „zítra 7:30“, návrh 11c): kolikátý den z kolika
 * a kdy se pokračuje v čase firmy. Oko je čte spojené „ · “, čtečka čárkou. Dnešek je dnešek firmy
 * (`today`); bez něj má pokračování den a datum.
 */
export function progressNote({ day, days, next_at }: Progress, today: string | null): readonly string[] {
  const done = day === 0 ? texts.progress.notStarted(days) : texts.progress.day(day, days);

  return next_at === null ? [done] : [done, texts.progress.at(dayWord(dateOf(next_at), today), clockOf(next_at))];
}

/** Den pokračování: „dnes“ a „zítra“ podle dneška firmy, jinak zkratka dne s datem („čt 12. 11.“). */
function dayWord(date: string, today: string | null): string {
  const relative: string | undefined = today === null ? undefined : texts.progress.relativeDays[daysBetween(today, date).length - 1];
  const day = calendarDay(date);

  return relative ?? `${weekdayShort(day)} ${shortDate(day)}`;
}

/**
 * Ztlumená nabídka po částech („nabídka 22. 10.“, „bez odpovědi“, návrh 11c); den nabídky v čase
 * firmy, z jiného roku, než je dnešek firmy, i s rokem.
 */
export function mutedNote(quotedAt: string | null, today: string | null): readonly string[] {
  if (quotedAt === null) return [texts.muted.unanswered];
  const year = calendarDay(today ?? dateOf(quotedAt)).year;

  return [texts.muted.quoted(dayOf(quotedAt, year)), texts.muted.unanswered];
}
