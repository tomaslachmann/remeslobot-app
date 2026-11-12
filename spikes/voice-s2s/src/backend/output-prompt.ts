// Oddíl promptu podle toho, kdo Báru vyslovuje. Zvuk z modelu: „Language and Pronunciation“ (znění zakladatele).
// Textový výstup čtený hlasem (hybrid `tts=azure|gemini`, pipeline, mozek režimu voice) volí `&prompt=`:
// výchozí = jazyk + textOutputPreamble beze změny, `tts` = oddíl „Spoken output“ ze spikes/voice-prompt (zápis
// čísel a dat slovy, žádné ohlašování úkonů). Varianty v registru, nový oddíl = nový záznam.
import { spokenOutputSection } from '../../../voice-prompt/prompt/spoken-output.ts';
import { languageSection } from '../speech/language.ts';
import { realtimeBrainCore, textOutputPreamble } from './prompt.ts';

export const audioOutputSection = `\n${languageSection}`;

const textSections: Record<string, string> = {
  default: `\n${languageSection}${textOutputPreamble}`,
  tts: `\n${spokenOutputSection}`,
};

export function textOutputSection(name: string | null): string {
  const section = textSections[name ?? 'default'];
  if (section === undefined) throw new Error(`Neznámý prompt ${name} (${Object.keys(textSections).join(', ')})`);
  return section;
}

/** Celý prompt textového mozku (pipeline, režim voice) bez profilu. */
export const textBrainInstructions = (name: string | null): string => `${realtimeBrainCore}${textOutputSection(name)}`;
