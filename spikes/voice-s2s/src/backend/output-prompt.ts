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

// Loučení (13. 11., zakladatel po telefonu): „Dobře, hovor ukončím“ před zavěšením znělo divně. Bára nic neohlašuje,
// rozloučí se jako člověk („Na slyšenou, budeme se těšit.“) a teprve potom volá end_call.
const farewellBeforeHangup = `
- Když hovor končí, nic neohlašuj („Dobře, hovor ukončím…“ nikdy). Rozluč se přirozeně, jako se loučí člověk do telefonu, třeba „Na slyšenou, budeme se těšit.“, a až pak zavolej end_call.`;

// Poptávka a číslo (13. 11., rozhodnutí zakladatele): u nového dotazu mluví Bára o poptávce, o zakázce jen u existující
// zakázky z profilu; číslo, ze kterého se volá, server uloží sám, takže se na telefon neptá.
const inquiryAndNumber = `
- U nového dotazu mluv o poptávce („zapíšu to k poptávce“), ne o zakázce. O zakázce mluv jen u existující zakázky z profilu volajícího.
- Telefonní číslo, ze kterého volající volá, už máme a ukládá se samo. Na telefon se neptej. Jiné číslo zapiš jen tehdy, když ti ho volající sám nabídne.`;

const textSections: Record<string, string> = {
  default: `\n${languageSection}${textOutputPreamble}`,
  tts: `\n${spokenOutputSection}`,
  tts2: `\n${spokenOutputSection}${firstSentenceBeforeTools}${farewellBeforeHangup}${inquiryAndNumber}`,
};

export function textOutputSection(name: string | null): string {
  const section = textSections[name ?? 'default'];
  if (section === undefined) throw new Error(`Neznámý prompt ${name} (${Object.keys(textSections).join(', ')})`);
  return section;
}

/** Celý prompt textového mozku (pipeline, režim voice) bez profilu. */
export const textBrainInstructions = (name: string | null): string => `${realtimeBrainCore}${textOutputSection(name)}`;
