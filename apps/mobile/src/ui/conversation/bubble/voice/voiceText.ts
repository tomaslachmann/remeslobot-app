import { formatSeconds } from '../../../useCountdown';

/** Zpráva nadiktovaná hlasem; délka nahrávky v sekundách, když ji obrazovka chce ukázat. */
export type Voice = { readonly seconds?: number };

/** Co poznámka řekne: „hlasem“ a k tomu délka nahrávky, je-li („0:06“). */
const voiceParts = ({ seconds }: Voice) => ['hlasem', ...(seconds === undefined ? [] : [formatSeconds(seconds)])];

/** Poznámka nad bublinou podle návrhu („hlasem“, nebo „hlasem · 0:06“). */
export function voiceNote(voice: Voice): string {
  return voiceParts(voice).join(' · ');
}

/** Totéž pro čtečku, bez tečky uprostřed („hlasem“, nebo „hlasem 0:06“). */
export function voiceNoteForReader(voice: Voice): string {
  return voiceParts(voice).join(' ');
}
