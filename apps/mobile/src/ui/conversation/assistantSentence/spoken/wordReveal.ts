import { useEffect, useRef, useState } from 'react';
import { motion } from '../../../theme';

const { sentenceWord: pace } = motion;

/** Pauza po slově podle jeho posledního znaku, jako v návrhu. Rytmus řeči, ne porozumění textu. */
const pauseAfter: Readonly<Record<string, number>> = {
  ',': pace.afterClause,
  ';': pace.afterClause,
  ':': pace.afterClause,
  '.': pace.afterSentence,
  '?': pace.afterSentence,
  '!': pace.afterSentence,
};

const samePrefix = (a: readonly string[], b: readonly string[]) => {
  const different = a.findIndex((word, index) => word !== b[index]);

  return different === -1 ? a.length : different;
};

const gapAfter = (word: string) => pace.step + (pauseAfter[word.at(-1) ?? ''] ?? 0);

/**
 * Řádky celých slov. Dokud text neskončil, poslední slovo bez mezery za ním se ještě nepočítá:
 * ze streamu chodí kousky uprostřed slova a rozepsané slovo by při doplnění poskočilo.
 */
export function wordLines(text: string, complete: boolean): readonly (readonly string[])[] {
  const end = Math.max(text.lastIndexOf(' '), text.lastIndexOf('\n'));
  const whole = complete ? text : text.slice(0, end + 1);

  return whole
    .trim()
    .split('\n')
    .map((line) => line.split(' ').filter((word) => word !== ''));
}

/**
 * Kolik slov už je vidět. Tempo drží čas od předchozího slova: kousky ze streamu ho nezrychlí
 * ani nezdrží, slova čekají ve frontě. S „Omezit pohyb“ je vidět všechno hned; dokud systém
 * neodpověděl (`null`), nic. `onDone` zavolá, až doběhne celý hotový text.
 */
export function useWordReveal(words: readonly string[], complete: boolean, reduceMotion: boolean | null, onDone?: () => void) {
  const [shown, setShown] = useState(0);
  const [known, setKnown] = useState(words);
  const done = useRef(onDone);
  // Text se změnil jinak než doplněním (další volání modelu, hotový záznam): od rozdílu znovu.
  if (known !== words) {
    setKnown(words);
    setShown(Math.min(shown, samePrefix(known, words)));
  }
  const said = words.join(' ');
  const visible = reduceMotion ? words.length : shown;
  const previous = words[shown - 1];
  const delay = reduceMotion === false && shown < words.length ? (previous === undefined ? pace.firstAfter : gapAfter(previous)) : null;
  const last = words.at(-1);
  const finished = reduceMotion !== null && complete && visible >= words.length;
  const settle = reduceMotion || last === undefined ? 0 : gapAfter(last) + pace.tail;
  // Věta doběhla, když ji nikdo nečekal, a později se na ni čeká zas: ohlásí se i tehdy.
  const awaited = onDone !== undefined;

  useEffect(() => {
    done.current = onDone;
  }, [onDone]);

  useEffect(() => {
    if (delay === null) return undefined;
    const timer = setTimeout(() => setShown(shown + 1), delay);

    return () => clearTimeout(timer);
  }, [delay, shown]);

  useEffect(() => {
    if (!finished || !awaited) return undefined;
    const timer = setTimeout(() => done.current?.(), settle);

    return () => clearTimeout(timer);
  }, [awaited, finished, said, settle]);

  return visible;
}
