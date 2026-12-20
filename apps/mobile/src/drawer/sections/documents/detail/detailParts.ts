import type { ReactNode } from 'react';
import { StyleSheet } from 'react-native';
import { clockOf } from '@/time/calendar/calendarDates';
import { dayOf } from '@/time/calendar/dayOf';
import type { ChapterStep } from '@/ui/drawer/chapter/open/stepStates';
import { colors, spacing, typography } from '@/ui/theme';

/** Stav nad nadpisem a věta pod ním pro `PageHeader` detailu dokladu; věta, která není, v hlavičce není. */
export const headerOf = (above: ReactNode, lead: string | undefined): { above?: ReactNode; lead?: string } => ({ above, ...(lead === undefined ? {} : { lead }) });

/** Krok příběhu dokladu: kód ze serveru, slovo kroku (`undefined`, když kód aplikace nezná), čas a případná věta za časem. */
export type StoryEntry = { readonly label: string | undefined; readonly at: string; readonly note?: (when: string) => string };

/**
 * Kroky příběhu odshora nejnovější (server je posílá od nejstaršího), každý hotový s dnem a časem v čase firmy (rok jen
 * z jiného roku než `year`). Krok bez slova (kód, který aplikace nezná) se vynechá. Společné pro detail faktury a nabídky.
 */
export function doneSteps(entries: readonly StoryEntry[], year: number): readonly ChapterStep[] {
  return [...entries].reverse().flatMap(({ label, at, note }) => {
    const when = `${dayOf(at, year)} ${clockOf(at)}`;

    return label === undefined ? [] : [{ state: 'done', label, note: note === undefined ? when : note(when) } satisfies ChapterStep];
  });
}

/** Styly detailu dokladu: akce pod hlavičkou, nadpis oddílu a věcná poznámka. */
export const detailStyles = StyleSheet.create({
  actions: { gap: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
