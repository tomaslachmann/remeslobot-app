import { useState } from 'react';
import { calendarDay, clockOf, dateOf, shortDate } from '@/time/calendar/calendarDates';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { thinkingTexts as texts } from '../thinking/thinkingTexts';
import type { SilentDay, SilentDecision } from './useSilentDays';

const isReason = (reason: string): reason is keyof typeof texts.reasons => Object.hasOwn(texts.reasons, reason);
const isSubject = (type: string): type is keyof typeof texts.subjects => Object.hasOwn(texts.subjects, type);

/** Nad kým parťák zvažoval: jméno zákazníka, jinak slovo pro druh subjektu. */
const subjectOf = ({ customer, subject_type }: SilentDecision) => customer?.name ?? customer?.short_name ?? (isSubject(subject_type) ? texts.subjects[subject_type] : texts.unknownSubject);

/** Kdy a proč mlčel („11:00 · čeká se na zákazníka“), u odkladu i kdy se podívá znovu. */
function reasonOf({ at, reason, revisit_at }: SilentDecision, assistant: Assistant): string {
  const why = (isReason(reason) ? texts.reasons[reason] : texts.unknownReason)(assistant);
  const again = revisit_at === null ? [] : [texts.revisit(shortDate(calendarDay(dateOf(revisit_at))), clockOf(revisit_at))];

  return [clockOf(at), why, ...again].join(' · ');
}

type Props = {
  day: SilentDay;
  /** Ťuknutí na mlčení u zákazníka: do jeho místnosti. */
  onOpen: (roomId: string) => void;
};

/**
 * Mlčení složené za den (#197, zakladatel 3. 11. 2026: „Složene za den“): jeden řádek „Zvažovala 6×, mlčela 4×“.
 * Ťuknutím se rozbalí na jednotlivá mlčení a odklady od nejnovějšího: u koho, kdy a proč. Den, kdy parťák jen
 * jednal, rozbalit nejde. Mezi řádky jsou linky jako mezi kroky.
 */
export function SilentDayRow({ day, onOpen }: Props) {
  const assistant = useAssistant();
  const [expanded, setExpanded] = useState(false);
  const expandable = day.decisions.length > 0;

  return (
    <DividedRows look="drawer">
      <ListRow
        title={texts.silentDay(day.considered, day.silent, assistant)}
        {...(expandable ? { onPress: () => setExpanded(!expanded), expanded, trailing: { kind: 'value', text: expanded ? texts.collapse : texts.expand } as const } : {})}
      />
      {expanded
        ? day.decisions.map((decision) => {
            const { room_id } = decision;

            return <ListRow key={decision.id} title={subjectOf(decision)} subtitle={reasonOf(decision, assistant)} {...(room_id === undefined ? {} : { onPress: () => onOpen(room_id) })} />;
          })
        : null}
    </DividedRows>
  );
}
