import { useEffect, useMemo, useRef, useState } from 'react';
import type { ConversationEntry } from '@/conversation/conversationSource';
import { useReduceMotion } from '@/ui/motion/useReduceMotion';
import { advanced, answerRecorded, answerRetracted, answerStarted, nextChangeAt, noThinking, sentenceSeen, thoughtHeard, turnFailed, turnsForgotten, turnWorking, type ThinkingState } from './thinkingRound';

/** Co o přemýšlení říká stream (`streamHandlers`). */
export type ThinkingEvents = {
  readonly thought: (turnId: string, text: string) => void;
  readonly working: (turnId: string) => void;
  readonly answer: (turnId: string) => void;
  readonly failed: (turnId: string) => void;
  /** Jádro odpověď stáhlo, tah pracuje na opravené (#1727). */
  readonly retracted: (turnId: string) => void;
};

/**
 * Přemýšlení v rozhovoru: stav kola drží tahle obrazovka, ne řádek v seznamu, ať řádek odjetý z
 * výřezu kolo nezastaví. Začátek pozná z poslední věty řemeslníka po otevření rozhovoru, odpověď
 * i ze záznamu (stream po výpadku nic nepošle). Co nepřijde, zastaví ticho `silenceMs`.
 */
export function useThinkingRound(today: readonly ConversationEntry[], settledSeq: number | null, silenceMs: number, forgotten: ReadonlySet<string>) {
  const [state, setState] = useState<ThinkingState>(noThinking);
  const kept = turnsForgotten(state, forgotten);
  if (kept !== state) setState(kept);
  const reduceMotion = useReduceMotion();
  // Přes ref: změna by obnovila `onMessage` a s ním spojení.
  const moving = useRef(!reduceMotion);
  useEffect(() => {
    moving.current = !reduceMotion;
  }, [reduceMotion]);

  // Jen nejnovější: asistentův záznam nemá vazbu na otázku a koule pod větou, na kterou žádný tah nepřijde, je horší než chvíle prázdna.
  const newest = today.at(-1);
  const awaited = settledSeq !== null && newest?.author === 'tradesman' && newest.seq > settledSeq ? newest.seq : null;
  const answer = settledSeq === null ? undefined : today.findLast((entry) => entry.author === 'assistant' && entry.text !== null && entry.seq > settledSeq);
  const answerSeq = answer?.seq;
  const answerTurn = answer?.turn_id ?? null;

  // I po konci kola: věta, která přišla, když ještě běželo, na kouli teprve čeká.
  const noRound = state.round === null;
  const unclaimed = state.round?.sentenceSeq === 0;
  useEffect(() => {
    if (awaited !== null && (noRound || unclaimed)) setState((current) => sentenceSeen(current, awaited, Date.now()));
  }, [awaited, noRound, unclaimed]);

  useEffect(() => {
    if (answerSeq !== undefined) setState((current) => answerRecorded(current, answerTurn, answerSeq, Date.now()));
  }, [answerSeq, answerTurn]);

  const nextAt = nextChangeAt(state, silenceMs);
  useEffect(() => {
    if (nextAt === null) return undefined;
    // Čas nejdřív `nextAt`: příliš brzy vystřelený časovač by jinak nic neposunul a nový by nevznikl.
    const timer = setTimeout(() => setState((current) => advanced(current, Math.max(Date.now(), nextAt), silenceMs)), Math.max(0, nextAt - Date.now()));

    return () => clearTimeout(timer);
  }, [nextAt, silenceMs]);

  const events = useMemo<ThinkingEvents>(
    () => ({
      thought: (turnId, text) => setState((current) => thoughtHeard(current, turnId, text, Date.now(), moving.current)),
      working: (turnId) => setState((current) => turnWorking(current, turnId, Date.now())),
      answer: (turnId) => setState((current) => answerStarted(current, turnId, Date.now())),
      failed: (turnId) => setState((current) => turnFailed(current, turnId)),
      retracted: (turnId) => setState((current) => answerRetracted(current, turnId, Date.now())),
    }),
    [],
  );

  return { thinking: kept, thinkingEvents: events };
}
