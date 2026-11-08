import { gapAfter } from '@/ui/conversation/assistantSentence/spoken/wordReveal';
import { thoughtWords, type ThoughtWord } from '@/ui/conversation/thinking/thoughtWords';
import { motion } from '@/ui/theme';

const { thinking: pace } = motion;

/** Přemýšlení, které doběhlo živě: sbalený řádek, dokud ho nenahradí uložený záznam. */
export type FinishedThought = { readonly text: string; readonly durationMs: number };

/**
 * Jedno kolo „Bára přemýšlí“ od věty řemeslníka po sbalení. `turnId` je `null`, dokud stream
 * neřekl, který tah to je: mezitím dýchá jen koule. Časy jsou hodiny telefonu.
 */
export type ThinkingRound = {
  readonly turnId: string | null;
  /** Věta, kterou kolo začalo; 0, když začalo až myšlenkou. Odpověď na starší větu ho neukončí. */
  readonly sentenceSeq: number;
  readonly startedAt: number;
  /** Pod 0,4 s se nic neukáže. */
  readonly appearsAt: number;
  readonly appeared: boolean;
  /** Poslední znamení, že tah běží. */
  readonly heardAt: number;
  /** Kdy přišla poslední myšlenka; `null` = zatím žádná. */
  readonly thoughtAt: number | null;
  /** Odpověď nebo konec tahu je tady a přemýšlení jí může uvolnit místo. */
  readonly answerAt: number | null;
  readonly text: string;
  readonly words: readonly ThoughtWord[];
};

export type ThinkingState = { readonly round: ThinkingRound | null; readonly finished: ReadonlyMap<string, FinishedThought> };

export const noThinking: ThinkingState = { round: null, finished: new Map() };

const roundFrom = (sentenceSeq: number, now: number, appearsAt: number): ThinkingRound => ({
  turnId: null,
  sentenceSeq,
  startedAt: now,
  appearsAt,
  appeared: false,
  heardAt: now,
  thoughtAt: null,
  answerAt: null,
  text: '',
  words: [],
});

const concerns = (round: ThinkingRound, turnId: string | null) => round.turnId === null || round.turnId === turnId;

/** Konec kola: co bylo slyšet, zůstane sbalené u tahu. Koule bez textu po sobě nic nenechá. */
function finish({ round, finished }: ThinkingState): ThinkingState {
  if (round === null || round.turnId === null || round.thoughtAt === null) return { round: null, finished };

  return { round: null, finished: new Map(finished).set(round.turnId, { text: round.text, durationMs: round.thoughtAt - round.startedAt }) };
}

/** Řemeslník něco řekl: koule se ukáže, jestli do 0,4 s nepřijde odpověď. Běžící kolo nepřeruší. */
export const sentenceSeen = (state: ThinkingState, seq: number, now: number): ThinkingState =>
  state.round === null ? { ...state, round: roundFrom(seq, now, now + pace.appearAfter) } : state;

/**
 * Přišla myšlenka: text jednoho volání modelu celý najednou. Další myšlenka téhož tahu se přehraje
 * za předchozí, myšlenka jiného tahu předchozí kolo ukončí. Nová myšlenka znamená, že tah běží dál.
 */
export function thoughtHeard(state: ThinkingState, turnId: string, text: string, now: number, moving: boolean): ThinkingState {
  const current = state.round !== null && concerns(state.round, turnId) ? state : finish(state);
  const round = current.round ?? roundFrom(0, now, now);
  const last = round.words.at(-1);
  const startsAt = !moving ? now : last ? Math.max(now, last.at + gapAfter(last.word, pace.word)) : Math.max(now, round.appearsAt + pace.firstWordAfter);
  const words = thoughtWords(text, startsAt, last ? last.line + 1 : 0, moving);

  return {
    ...current,
    round: {
      ...round,
      turnId,
      appeared: round.appeared || now >= round.appearsAt,
      heardAt: now,
      thoughtAt: now,
      answerAt: null,
      text: round.text === '' ? text : `${round.text}\n\n${text}`,
      words: [...round.words, ...words],
    },
  };
}

/** Tah běží dál (volání nástroje): koule smí dýchat. */
export function turnWorking(state: ThinkingState, turnId: string, now: number): ThinkingState {
  return state.round !== null && concerns(state.round, turnId) ? { ...state, round: { ...state.round, heardAt: now } } : state;
}

/**
 * Přišla odpověď nebo tah skončil. Koule bez textu zmizí hned, dýchala jen do odpovědi. Přemýšlení
 * s textem doběhne a sbalí se (`releaseAt`).
 */
export function answerStarted(state: ThinkingState, turnId: string | null, now: number): ThinkingState {
  const { round } = state;
  if (round === null || !concerns(round, turnId)) return state;
  if (round.thoughtAt === null) return finish(state);

  return { ...state, round: { ...round, heardAt: now, answerAt: round.answerAt ?? now } };
}

/** Odpověď přišla jako záznam (po výpadku ji stream nepošle). Odpověď na starší větu kolo nové věty nekončí. */
export function answerRecorded(state: ThinkingState, turnId: string | null, seq: number, now: number): ThinkingState {
  return state.round?.turnId === null && seq < state.round.sentenceSeq ? state : answerStarted(state, turnId, now);
}

/** Tah spadl: po přemýšlení nezůstane nic, věta nepřijde a sbalený řádek by neměl nad čím stát. */
export const turnFailed = (state: ThinkingState, turnId: string): ThinkingState =>
  state.round !== null && concerns(state.round, turnId) ? { round: null, finished: state.finished } : state;

/** Kdy se přemýšlení sbalí: 1,5 s po posledním slově, a dřív než je čím ho nahradit, ne (uživatel nekouká na prázdno). */
function releaseAt(round: ThinkingRound): number | null {
  const last = round.words.at(-1);

  return round.answerAt === null || last === undefined ? null : Math.max(round.answerAt, last.at + pace.settle);
}

/** Posune kolo v čase: ukázání, ticho (spadlý worker `done` nepošle), sbalení. */
export function advanced(state: ThinkingState, now: number, silenceMs: number): ThinkingState {
  if (state.round === null) return state;
  const shown = !state.round.appeared && now >= state.round.appearsAt ? { ...state.round, appeared: true } : state.round;
  const silent = now >= shown.heardAt + silenceMs;
  if (silent && shown.thoughtAt === null) return finish({ ...state, round: shown });
  const round = silent && shown.answerAt === null ? { ...shown, answerAt: now } : shown;
  const release = releaseAt(round);

  return release !== null && now >= release ? finish({ ...state, round }) : { ...state, round };
}

/** Kdy se má kolo posunout; `null` = není co čekat. */
export function nextChangeAt({ round }: ThinkingState, silenceMs: number): number | null {
  if (round === null) return null;
  const moments = [round.appeared ? null : round.appearsAt, releaseAt(round), round.answerAt === null ? round.heardAt + silenceMs : null];

  return Math.min(...moments.filter((moment) => moment !== null));
}
