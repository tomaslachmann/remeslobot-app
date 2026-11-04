import { formatSeconds } from '../../../useCountdown';

/** Zpráva nadiktovaná hlasem a délka nahrávky v sekundách. */
export type Voice = { readonly seconds: number };

/** Poznámka nad bublinou podle návrhu („hlasem · 0:06“). */
export function voiceNote({ seconds }: Voice): string {
  return `hlasem · ${formatSeconds(seconds)}`;
}

/** Totéž pro čtečku, bez tečky uprostřed („hlasem 0:06“). */
export function voiceNoteForReader({ seconds }: Voice): string {
  return `hlasem ${formatSeconds(seconds)}`;
}
