import { assistantSays } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Popisky souhlasu, po kterém odejde zpráva zákazníkovi (#2550): čas `at` je hotové znění ze serveru („ráno v 8:00“).
 * `only`: popisek „hned“, když není na výběr; bez něj platí `now`.
 */
export type SendLabels = { readonly now: string; readonly later: (at: string) => string; readonly only?: string };

/** Úkon karty proběhne hned, čeká jen zpráva: „Vystavit a poslat hned“ / „Vystavit, poslat ráno v 8:00“. */
const withAct = (act: string): SendLabels => ({ now: `${act} a poslat hned`, later: (at) => `${act}, poslat ${at}` });

/** Texty z ticketu #2550 (T1–T8, T14). „Zrušit …“ a „Poslat tuhle …“ s časem jsou návrh znění, schvaluje zakladatel. */
export const sendTimeTexts = {
  message: { now: 'Poslat hned', later: (at) => `Poslat ${at}` } satisfies SendLabels,
  issue: withAct('Vystavit'),
  cancel: withAct('Zrušit'),
  /** Jedna zpráva proti dohodě „sama nepiš“ (#2537). */
  release: { now: 'Poslat tuhle hned', later: (at) => `Poslat tuhle ${at}`, only: 'Poslat tuhle' } satisfies SendLabels,
  night: assistantSays('Je noc. Sama bych to poslala až ráno.', 'Je noc. Sám bych to poslal až ráno.'),
  tooLate: 'Ráno by ta zpráva přišla pozdě, jde poslat jen hned.',
  rings: 'Zákazníkovi teď pípne telefon.',
  waits: (at: string) => `Dobře. Odejde ${at}, do té doby to můžeš vrátit.`,
};
