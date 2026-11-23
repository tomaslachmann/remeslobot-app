// Falešný přepisovač pro zkoušku nasucho (spike #109), bez sítě a bez klíče: vrací text skriptu z proměnné
// DICTATION_FAKE_TEXT po segmentech (8 slov, řeč v audiu 0,5 s + 4 s × číslo segmentu, délka 3 s), podle hodin přijatého audia.
// Výsledky chodí se zpožděním 250–450 ms, každé 7. slovo je chybně a rozpracovaný text občas přepíše už zobrazené slovo.
// Slova z `hints` se nikdy nepokazí, takže běh s keyterms vychází lépe než bez nich.
import { normalize } from '../../dictation/text.ts';
import type { TranscriberFactory } from '../transcriber.ts';

const WORDS_PER_SEGMENT = 8;
const SPEECH_SECONDS = 3;
const PERIOD_SECONDS = 4;
const LEAD_SECONDS = 0.5;
const BYTES_PER_SECOND = 32_000;

export const fakeStt = (name: string): TranscriberFactory => ({
  name,
  open(handlers, options) {
    const all = (process.env.DICTATION_FAKE_TEXT ?? '').split(/\s+/).filter((word) => word !== '');
    const protectedWords = new Set(options.hints.flatMap((hint) => hint.split(/\s+/).map(normalize)));
    const shown = all.map((word, i) => ((i + 1) % 7 === 0 && !protectedWords.has(normalize(word)) ? 'chyba' : word));
    const segments = Array.from({ length: Math.ceil(shown.length / WORDS_PER_SEGMENT) }, (_, i) => shown.slice(i * WORDS_PER_SEGMENT, (i + 1) * WORDS_PER_SEGMENT));
    const timers = new Set<ReturnType<typeof setTimeout>>();
    const done = new Set<string>();
    let bytes = 0;
    let closed = false;
    let counter = 0;

    const later = (action: () => void) => {
      const timer = setTimeout(() => {
        timers.delete(timer);
        if (!closed) action();
      }, 250 + (counter++ % 3) * 100);
      timers.add(timer);
    };
    handlers.note('stt_open', { fake: true, words: all.length });

    const advance = () => {
      const now = bytes / BYTES_PER_SECOND;
      segments.forEach((segment, index) => {
        const start = LEAD_SECONDS + index * PERIOD_SECONDS;
        const end = start + SPEECH_SECONDS;
        for (let step = 0; step < 3; step++) {
          const key = `i${index}.${step}`;
          if (done.has(key) || now < start + 0.6 + step * 0.6) continue;
          done.add(key);
          const text = segment.slice(0, 2 * (step + 1)).map((word, i) => (step === 1 && index % 2 === 0 && i === 0 ? 'xx' : word)).join(' ');
          later(() => handlers.transcript({ kind: 'interim', text, start, end: start + 0.6 + step * 0.6, endOfUtterance: false }));
        }
        const finalKey = `f${index}`;
        if (!done.has(finalKey) && now >= end + options.endpointingMs / 1000) {
          done.add(finalKey);
          later(() => handlers.transcript({ kind: 'final', text: segment.join(' '), start, end, endOfUtterance: true }));
        }
      });
    };

    return {
      send(audio) {
        bytes += audio.length;
        advance();
      },
      close() {
        // Dosud nevydané segmenty (konec streamu) se vydají jako poslední finály.
        advance();
        setTimeout(() => {
          closed = true;
          for (const timer of timers) clearTimeout(timer);
        }, 1500);
      },
    };
  },
});
