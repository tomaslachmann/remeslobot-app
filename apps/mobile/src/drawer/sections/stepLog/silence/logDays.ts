import { dateOf } from '@/time/calendar/calendarDates';
import type { LoggedStep } from '../useSteps';
import type { SilentDay } from './useSilentDays';

/** Den deníku: jeho kroky v pořadí ze serveru, počet kroků za celý den a mlčení toho dne (`null`, když parťák nezvažoval). */
export type LogDay = { readonly date: string; readonly count: number | null; readonly steps: LoggedStep[]; readonly silence: SilentDay | null };

/**
 * Kroky po dnech firmy, ve kterých se staly, a k nim mlčení složené za den (#197). Kroky aplikace nepřeskládá a počet
 * dne je ze serveru za celý den. Den, kdy parťák jen mlčel, má vlastní řádek bez kroků; ukáže se, až když je jisté,
 * že mezi načtenými kroky nechybí starší den: je novější než nejstarší načtený krok, nebo už jsou načtené všechny
 * kroky (`complete`). Dny jdou od nejnovějšího.
 */
export function logDays(steps: readonly LoggedStep[], silent: readonly SilentDay[], complete: boolean): readonly LogDay[] {
  const days: LogDay[] = [];
  for (const step of steps) {
    const date = dateOf(step.at);
    const last = days.length === 0 ? undefined : days[days.length - 1];
    if (last?.date === date) last.steps.push(step);
    else days.push({ date, count: step.dayCount, steps: [step], silence: null });
  }
  const oldest = days.length === 0 ? null : days[days.length - 1].date;
  const merged: LogDay[] = [];
  let next = 0;
  for (const silence of silent) {
    while (next < days.length && days[next].date > silence.date) merged.push(days[next++]);
    if (next < days.length && days[next].date === silence.date) merged.push({ ...days[next++], silence });
    else if (complete || (oldest !== null && silence.date > oldest)) merged.push({ date: silence.date, count: null, steps: [], silence });
  }

  return [...merged, ...days.slice(next)];
}
