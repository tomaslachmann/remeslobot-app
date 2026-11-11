import { badgeKinds, type BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { drawerTexts } from '../../../drawerTexts';
import type { RecordRow } from '../../../records/recordSource';
import { jobStatusWord } from '../status/jobStatusWord';

/** Co o zakázce řekne řádek výpisu i hlavička detailu (#949). */
type JobGlance = NonNullable<RecordRow['job']>;

/** Klíč věty stavu z kontraktu (`waiting_on_you`, `proposed`, `waiting_on_customer`). */
export type JobSentenceName = NonNullable<JobGlance['sentence']>;

/** Odznak zakázky: vzhled a ikona z registru odznaků a slova, která řekne. */
export type JobBadge = { readonly kind: BadgeKindName; readonly text: string };

/** Věta stavu: odznak, který z ní je, podle zákazníka zakázky. */
type JobSentence = (customer: JobGlance['customer']) => JobBadge;

const texts = drawerTexts.jobs.sentence;

/** Neutrální odznak zakázky (návrh 11c a 25b: Plocha, popředí inkSoft), stejný jako „Rozdělaná“ v kapitole. */
const QUIET: BadgeKindName = 'inProgress';

/**
 * Registr vět stavu podle klíče ze serveru (zakladatel 10. 11. 2026: „Stačí tři“). Slova má
 * aplikace, server jen klíč. „Čeká na tebe“ je odznak Pozor z registru odznaků: řemeslník je na
 * tahu. Nová věta = nový záznam tady; řádek ani detail se podle věty nevětví.
 */
const sentences = {
  waiting_on_you: () => ({ kind: 'waitingForYou', text: badgeKinds.waitingForYou.label }),
  proposed: () => ({ kind: QUIET, text: texts.proposed }),
  // 4. pád krátkého jména, jak ho dodal model (#458); aplikace ho ze jména neodvozuje (ADR 0041).
  waiting_on_customer: ({ name_forms }) => ({ kind: QUIET, text: texts.waitingOnCustomer(name_forms?.accusative ?? null) }),
} satisfies Record<JobSentenceName, JobSentence>;

const byName: ReadonlyMap<string, JobSentence> = new Map(Object.entries(sentences));

/**
 * Odznak zakázky se stavem `status`: věta stavu, když ji server poslal a aplikace ji zná, jinak
 * slovo stavu (uzavřená zakázka a zakázka, na kterou žádná věta neplatí). Stav, který aplikace
 * nezná (novější server), odznak nemá.
 */
export function jobBadge(status: string | null, glance: Pick<JobGlance, 'sentence' | 'customer'> | null): JobBadge | undefined {
  const sentence = glance?.sentence == null ? undefined : byName.get(glance.sentence);

  if (glance !== null && sentence !== undefined) return sentence(glance.customer);
  const word = status === null ? undefined : jobStatusWord(status);

  return word === undefined ? undefined : { kind: QUIET, text: word };
}
