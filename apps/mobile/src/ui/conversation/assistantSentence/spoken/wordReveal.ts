import { useEffect, useRef, useState } from 'react';
import type { LineMark } from '@/ui/conversation/assistantSentence/markup/lineKind';
import { sentenceLines, type TextRun } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { motion } from '@/ui/theme';

const { sentenceWord: pace } = motion;

/** Tempo slov: krok a pauza za čárkou a za koncem věty. */
export type WordPace = { readonly step: number; readonly afterClause: number; readonly afterSentence: number };

/** Druh pauzy po slově podle jeho posledního znaku, jako v návrhu. Rytmus řeči, ne porozumění textu. */
const pauseKinds: Readonly<Record<string, 'afterClause' | 'afterSentence'>> = {
  ',': 'afterClause',
  ';': 'afterClause',
  ':': 'afterClause',
  '.': 'afterSentence',
  '?': 'afterSentence',
  '!': 'afterSentence',
};

const isDigit = (char: string | undefined) => char !== undefined && char >= '0' && char <= '9';

/**
 * Pauza po slově navíc proti běžnému kroku; 0 = slovo pauzu nedělá. Když `next` začíná číslicí,
 * číslo pokračuje („29. 10.“) a řeč se před ním nezastaví. Rytmus nad znaky, ne porozumění textu.
 */
export const pauseAfter = (word: string, wordPace: WordPace, next?: string) => {
  const kind = pauseKinds[word.at(-1) ?? ''];

  return kind === undefined || isDigit(next?.[0]) ? 0 : wordPace[kind];
};

const samePrefix = (a: readonly string[], b: readonly string[]) => {
  const different = a.findIndex((word, index) => word !== b[index]);

  return different === -1 ? a.length : different;
};

/** Čas od slova po další slovo. */
export const gapAfter = (word: string, wordPace: WordPace = pace, next?: string) => wordPace.step + pauseAfter(word, wordPace, next);

/** Slovo věty: `plain` řídí tempo, `runs` říká, co je v něm tučné (i jen kus: „11:00“ tučně, „:“ ne). */
export type SpokenWord = { readonly plain: string; readonly runs: readonly TextRun[] };

export type SpokenLine = { readonly mark: LineMark | null; readonly words: readonly SpokenWord[] };

/** Kousky stejné váhy rozsekané na slova; slovo může přes hranici váhy přecházet. */
function wordsOf(runs: readonly TextRun[]): readonly SpokenWord[] {
  const words: TextRun[][] = [[]];
  for (const { text, emphasis } of runs) {
    text.split(' ').forEach((piece, index) => {
      if (index > 0) words.push([]);
      if (piece !== '') words.at(-1)?.push({ text: piece, emphasis });
    });
  }

  return words.filter((word) => word.length > 0).map((word) => ({ plain: word.map((run) => run.text).join(''), runs: word }));
}

/**
 * Řádky celých slov bez značek. Dokud text neskončil, poslední slovo bez mezery za ním se ještě
 * nepočítá: ze streamu chodí kousky uprostřed slova a rozepsané slovo by při doplnění poskočilo.
 * Kousek bez mezery tak nikdy nebude holá značka; po něm už značky převede `sentenceLines`.
 */
export function wordLines(text: string, complete: boolean): readonly SpokenLine[] {
  const end = Math.max(text.lastIndexOf(' '), text.lastIndexOf('\n'));
  const whole = complete ? text : text.slice(0, end + 1);

  return sentenceLines(whole).map(({ mark, runs }) => ({ mark, words: wordsOf(runs) }));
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
