// Jak text odpovědi rozdělit na požadavky Gemini TTS (`&gsplit=`). Varianty v registru:
// `sentence` = každá věta zvlášť (nejnižší latence dalších vět, nejvíc požadavků),
// `first` = první věta hned, zbytek odpovědi jedním požadavkem po konci textu. Tier 1 má na TTS model
// 100 požadavků denně (12. 11., chyba 429 generate_requests_per_model_per_day), `first` jich bere asi polovinu
// a hlas nedostane osamocené zlomky („listopadu odpoledne.“), ke kterým si přidává slova.
import { SentenceChunker } from '../../../../voice-latency/src/reply/model/sentences.ts';

export type Segmenter = {
  /** Delta textu; vrátí segmenty, které už jdou do syntézy. */
  push(text: string): string[];
  /** Konec odpovědi: zbytek jako poslední segment. */
  flush(): string | null;
};

function firstThenRest(): Segmenter {
  const chunker = new SentenceChunker();
  const rest: string[] = [];
  let firstSent = false;
  return {
    push(text) {
      const sentences = chunker.push(text);
      if (firstSent) {
        rest.push(...sentences);
        return [];
      }
      const [first, ...others] = sentences;
      if (first === undefined) return [];
      firstSent = true;
      rest.push(...others);
      return [first];
    },
    flush() {
      const tail = chunker.flush();
      if (tail !== null) rest.push(tail);
      const joined = rest.splice(0).join(' ');
      return joined === '' ? null : joined;
    },
  };
}

const segmenters: Record<string, () => Segmenter> = {
  sentence: () => new SentenceChunker(),
  first: firstThenRest,
};

export function segmenterNamed(name: string): Segmenter {
  const create = segmenters[name];
  if (create === undefined) throw new Error(`Neznámé dělení ${name} (${Object.keys(segmenters).join(', ')})`);
  return create();
}
