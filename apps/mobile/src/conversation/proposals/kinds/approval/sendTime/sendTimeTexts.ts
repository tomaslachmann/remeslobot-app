import { capitalized } from '@/time/calendar/calendarDates';
import { assistantSays } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Popisky souhlasu, po kterém odejde zpráva zákazníkovi (#2550): čas `at` je hotové znění ze serveru („ráno v 8:00“).
 * `only`: popisek „hned“, když není na výběr; bez něj platí `now`.
 */
export type SendLabels = { readonly now: string; readonly later: (at: string) => string; readonly only?: string };

/** Úkon karty proběhne hned, čeká jen zpráva: „Vystavit a poslat hned“ / „Vystavit, poslat ráno v 8:00“. */
const withAct = (act: string): SendLabels => ({ now: `${act} a poslat hned`, later: (at) => `${act}, poslat ${at}` });

/** Texty z ticketu #2550 (T1–T8). Zbytek, věta o noci a T14: zakladatel 30. a 31. 12. 2026. */
export const sendTimeTexts = {
  message: { now: 'Poslat hned', later: (at) => `Poslat ${at}` } satisfies SendLabels,
  issue: withAct('Vystavit'),
  cancel: withAct('Zrušit'),
  /** Přesun: domluvený termín platí, dokud zákazník nový nepotvrdí, takže se jen navrhne. */
  move: { now: 'Navrhnout hned', later: (at) => `Navrhnout ${at}` } satisfies SendLabels,
  quote: { now: 'Poslat nabídku hned', later: (at) => `Poslat nabídku ${at}` } satisfies SendLabels,
  /** Jedna zpráva proti dohodě „sama nepiš“ (#2537). */
  release: { now: 'Poslat tuhle hned', later: (at) => `Poslat tuhle ${at}`, only: 'Poslat tuhle' } satisfies SendLabels,
  night: assistantSays('Je noc. Radši bych s tím počkala.', 'Je noc. Radši bych s tím počkal.'),
  tooLate: (at: string) => `${capitalized(at)} už by zpráva přišla pozdě. Můžu ji poslat jen hned.`,
  rings: 'Zákazníkovi teď pípne telefon.',
  waits: (at: string) => `Dobře. Odejde ${at}, do té doby to můžeš vrátit.`,
};
