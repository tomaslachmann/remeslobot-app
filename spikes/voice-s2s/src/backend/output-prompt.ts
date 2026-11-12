// Oddíl promptu podle toho, kdo Báru vyslovuje. Zvuk z modelu: „Language and Pronunciation“ (znění zakladatele).
// Textový výstup čtený hlasem (hybrid `tts=azure|gemini`, pipeline, mozek režimu voice) volí `&prompt=`:
// výchozí = jazyk + textOutputPreamble beze změny, `tts` (a `tts2` s první větou před nástrojem) = oddíl „Spoken output“ ze spikes/voice-prompt (zápis
// čísel a dat slovy, žádné ohlašování úkonů). Varianty v registru, nový oddíl = nový záznam.
import { spokenOutputSection } from '../../../voice-prompt/prompt/spoken-output.ts';
import { languageSection } from '../speech/language.ts';
import { realtimeBrainCore, textOutputPreamble } from './prompt.ts';

export const audioOutputSection = `\n${languageSection}`;

// `tts2`: „Spoken output“ s doplňkem manažera (12. 11.). S `tts` Realtime v textu volá zápis potichu ještě před
// první větou, a první zvuk tak čeká na celé kolo nástroje (+~1 s proti výchozímu promptu). Zdroj oddílu
// ve spike/18-prompt je jen pro čtení, proto doplněk zvlášť.
const firstSentenceBeforeTools = `
- Když odpověď potřebuje zápis nebo nástroj, nejdřív řekni krátkou větu k věci (např. „Dobře, rozumím.“), pak volej nástroj. Zápis neohlašuj, ale nečekej s první větou na nástroj.`;

const textSections: Record<string, string> = {
  default: `\n${languageSection}${textOutputPreamble}`,
  tts: `\n${spokenOutputSection}`,
  tts2: `\n${spokenOutputSection}${firstSentenceBeforeTools}`,
};

export function textOutputSection(name: string | null): string {
  const section = textSections[name ?? 'default'];
  if (section === undefined) throw new Error(`Neznámý prompt ${name} (${Object.keys(textSections).join(', ')})`);
  return section;
}

/** Celý prompt textového mozku (pipeline, režim voice) bez profilu. */
export const textBrainInstructions = (name: string | null): string => `${realtimeBrainCore}${textOutputSection(name)}`;
