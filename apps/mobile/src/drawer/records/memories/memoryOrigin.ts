import { drawerTexts } from '../../drawerTexts';
import { dayOf } from '../../sections/jobs/detail/jobDates';
import type { RecordRow } from '../recordSource';

const texts = drawerTexts.memories;

type Author = NonNullable<NonNullable<RecordRow['memory']>['author']>;
type ToldBy = { readonly you: string; readonly colleague: (name: string) => string };

/** Slova původu, u kterého záleží na tom, kdo to Báře řekl; ostatní původy mají jen své slovo. */
const toldBy: Readonly<Record<string, ToldBy>> = texts.toldBy;

/**
 * Řádek pod pamětí (návrh 11b): odkud to Bára ví a kdy si to zapamatovala, a dokdy paměť platí
 * („řekl Pavel 12. 3. · už neplatí“). Kdo z firmy to řekl, říká původ jménem nebo „řekl jsi“
 * (zakladatel 11. 11. 2026); když se neví, zůstane slovo původu. Původ, který aplikace nezná
 * (novější server), slovo nemá a zbude jen den. Den z jiného roku, než je `now`, nese i rok.
 */
export function memoryOrigin({ origin, date, memory }: RecordRow, now: Date): string {
  const year = now.getFullYear();
  const word: string | undefined = origin === null ? undefined : (spokenAuthor(toldBy[origin], memory?.author ?? null) ?? texts.origin[origin]);
  const until = memory?.valid_until ?? null;
  const validity = until === null ? undefined : Date.parse(until) <= now.getTime() ? texts.lapsed : texts.validUntil(dayOf(until, year));
  const told = [word, date === null ? undefined : dayOf(date, year)].filter((part) => part !== undefined).join(' ');

  return [told, validity].filter((part) => part !== undefined && part !== '').join(' · ');
}

/** „řekl jsi“, nebo „řekl Pavel“; `undefined`, když na autorovi u původu nezáleží nebo se neví. */
function spokenAuthor(words: ToldBy | undefined, author: Author | null): string | undefined {
  if (words === undefined || author === null) return undefined;
  if (author.you) return words.you;

  return author.name === null ? undefined : words.colleague(author.name);
}
