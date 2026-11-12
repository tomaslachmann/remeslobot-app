// Oddíl c) nápověda pro přepis volajícího. Dvě cesty podle přepisu (research.md, oddíl 3):
// - OpenAI (Realtime `audio.input.transcription`, gpt-transcribe / gpt-live-transcribe): volný `prompt`
//   popisuje nahrávku, `keywords` nesou doslovné výrazy. Prompt neopakuje úlohu („přepiš…“).
// - MAI-Transcribe (Azure): vlastní prompt nemá, jen phrase list (`phraseList.phrases`, ve streamu
//   PhraseListGrammar; ve voice-latency jde přes `hints` azureStt). Podpora pro cs-CZ v dokumentaci nejasná.
// Seznam výrazů se skládá z dat hovoru (profil volajícího, firma, region), ne z ručního slovníku češtiny.
// Co dělat s nejistým číslem nebo jménem, říká mozku oddíl a) „Nejisté údaje z přepisu“.

/** Popis nahrávky pro `transcription.prompt` (OpenAI). Krátký, česky, bez pokynů k úloze. */
export const transcriptionPrompt =
  'Telefonát v češtině: zákazník volá asistentce řemeslníka kvůli opravě nebo zakázce. Říká své jméno, adresu v Česku s číslem domu, telefonní číslo po skupinách číslic, den a čas. Hovor je po telefonu, může být šum.';

export type HintSource = {
  /** Jméno volajícího z profilu podle čísla (pokud je). */
  callerName?: string;
  /** Jméno řemeslníka a název firmy. */
  tradesman: string[];
  /** Obce a ulice z regionu firmy a z otevřených zakázek volajícího. */
  places: string[];
  /** Obor a druhy prací z profilu firmy (např. „plovoucí podlaha“, „zaměření“). */
  services: string[];
};

/**
 * Výrazy pro `keywords` (OpenAI) nebo phrase list (MAI/Azure). Jen data hovoru, bez duplicit, nejvýš
 * `limit` položek (vícejazyčný phrase list Azure: nejvýš 200 frází a 3 200 znaků; OpenAI limit neuvádí).
 * Znaky `<`, `>` a konec řádku OpenAI v klíčových slovech odmítá, takové položky se vynechají.
 */
export function transcriptionHints(source: HintSource, limit = 100): string[] {
  const all = [source.callerName, ...source.tradesman, ...source.places, ...source.services];
  const clean = all.filter((hint): hint is string => typeof hint === 'string' && hint.trim() !== '' && ![...'<>\n'].some((char) => hint.includes(char)));
  return [...new Set(clean.map((hint) => hint.trim()))].slice(0, limit);
}
