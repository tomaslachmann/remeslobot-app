import { gapAfter } from '@/ui/conversation/assistantSentence/spoken/wordReveal';
import { thoughtWords, type ThoughtWord } from '@/ui/conversation/thinking/thoughtWords';
import { motion } from '@/ui/theme';

const { thinking: pace } = motion;

/** Co ukazuje sbalený řádek. */
export type CollapsedThought = { readonly text: string; readonly durationMs: number };

/** Přemýšlení, které doběhlo živě: sbalený řádek, dokud ho nenahradí uložený záznam. Začátek drží pro tah, který po tichu pokračuje. */
export type FinishedThought = CollapsedThought & { readonly startedAt: number };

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

export type ThinkingState = {
  readonly round: ThinkingRound | null;
  readonly finished: ReadonlyMap<string, FinishedThought>;
  /** Poslední věta, pro kterou kolo běželo: ticho po ní nesmí spustit kolo pro tutéž větu znovu. */
  readonly lastSentenceSeq: number;
};

export const noThinking: ThinkingState = { round: null, finished: new Map(), lastSentenceSeq: 0 };

const roundFrom = (sentenceSeq: number, startedAt: number, appearsAt: number): ThinkingRound => ({
  turnId: null,
  sentenceSeq,
  startedAt,
  appearsAt,
  appeared: false,
  heardAt: startedAt,
  thoughtAt: null,
  answerAt: null,
  text: '',
  words: [],
});

/** Záznam věty může dorazit až po první myšlence jejího tahu; pozdější věta je nová, ne tahle. */
const SENTENCE_LATE_BY_MS = 1_000;

const concerns = (round: ThinkingRound, turnId: string | null) => round.turnId === null || round.turnId === turnId;

/** Konec kola: co bylo slyšet, zůstane sbalené u tahu. Koule bez textu po sobě nic nenechá. */
function finish(state: ThinkingState): ThinkingState {
  const { round, finished } = state;
  if (round === null || round.turnId === null || round.thoughtAt === null) return { ...state, round: null };
  const thought = { text: round.text, startedAt: round.startedAt, durationMs: round.thoughtAt - round.startedAt };

  return { ...state, round: null, finished: new Map(finished).set(round.turnId, thought) };
}

/**
 * Řemeslník něco řekl: koule se ukáže, jestli do 0,4 s nepřijde odpověď. Běžící kolo nepřeruší, věta
 * počká, až skončí. Kolo, které právě začala myšlenka, si větu vezme za svou: záznam věty dorazil později.
 * Kolo z dřívějšího tahu (znovu otevřený rozhovor, pokračování po tichu) běží déle a novou větu si nevezme.
 */
export function sentenceSeen(state: ThinkingState, seq: number, now: number): ThinkingState {
  const { round } = state;
  if (seq <= state.lastSentenceSeq) return state;
  if (round === null) return { ...state, lastSentenceSeq: seq, round: roundFrom(seq, now, now + pace.appearAfter) };

  return round.sentenceSeq === 0 && now - round.startedAt <= SENTENCE_LATE_BY_MS ? { ...state, lastSentenceSeq: seq, round: { ...round, sentenceSeq: seq } } : state;
}

/** Kolo pro myšlenku, před kterou žádné neběželo. Tah, který po tichu pokračuje, naváže na svůj text a začátek. */
function roundForThought({ finished }: ThinkingState, turnId: string, now: number): ThinkingRound {
  const earlier = finished.get(turnId);

  return earlier === undefined ? roundFrom(0, now, now) : { ...roundFrom(0, earlier.startedAt, now), text: earlier.text };
}

/**
 * Přišla myšlenka: text jednoho volání modelu celý najednou. Další myšlenka téhož tahu se přehraje
 * za předchozí, myšlenka jiného tahu předchozí kolo ukončí. Nová myšlenka znamená, že tah běží dál.
 * Myšlenka bez jediného slova (`**`) není co přehrát, jen dokládá, že tah běží.
 */
export function thoughtHeard(state: ThinkingState, turnId: string, text: string, now: number, moving: boolean): ThinkingState {
  if (thoughtWords(text, now, 0, moving).length === 0) return turnWorking(state, turnId, now);
  const current = state.round !== null && concerns(state.round, turnId) ? state : finish(state);
  const round = current.round ?? roundForThought(current, turnId, now);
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

/**
 * Jádro odpověď stáhlo (#1727): tah běží dál a opravená odpověď teprve přijde. Kolo tahu, které ještě
 * doběhá, na ni čeká znovu. Skončené kolo se vrátí jako koule, ukáže se po 0,4 s jako po větě, a sbalený
 * řádek tahu mezitím ustoupí. Kolo jiného tahu se nemění.
 */
export function answerRetracted(state: ThinkingState, turnId: string, now: number): ThinkingState {
  const { round } = state;
  if (round !== null) return concerns(round, turnId) ? { ...state, round: { ...round, turnId, heardAt: now, answerAt: null } } : state;

  return { ...state, round: { ...roundFrom(0, now, now + pace.appearAfter), turnId } };
}

/** Odpověď přišla jako záznam (po výpadku ji stream nepošle). Odpověď na starší větu kolo nové věty nekončí. */
export function answerRecorded(state: ThinkingState, turnId: string | null, seq: number, now: number): ThinkingState {
  return state.round?.turnId === null && seq < state.round.sentenceSeq ? state : answerStarted(state, turnId, now);
}

/** Tah spadl: po přemýšlení nezůstane nic, věta nepřijde a sbalený řádek by neměl nad čím stát. */
export const turnFailed = (state: ThinkingState, turnId: string): ThinkingState =>
  state.round !== null && concerns(state.round, turnId) ? { ...state, round: null } : state;

/** Obsah tahů `forgotten` z rozhovoru zmizel: ani živé kolo, ani sbalený řádek ho nedrží. Beze změny vrací týž stav. */
export function turnsForgotten(state: ThinkingState, forgotten: ReadonlySet<string>): ThinkingState {
  const playing = state.round?.turnId ?? null;
  const dropRound = playing !== null && forgotten.has(playing);
  const finished = [...state.finished].filter(([turnId]) => !forgotten.has(turnId));
  if (!dropRound && finished.length === state.finished.size) return state;

  return { ...state, round: dropRound ? null : state.round, finished: new Map(finished) };
}

/** Kdy se přemýšlení sbalí: 1,5 s po posledním slově, a dřív než je čím ho nahradit, ne (uživatel nekouká na prázdno). */
function releaseAt(round: ThinkingRound): number | null {
  if (round.answerAt === null) return null;
  const last = round.words.at(-1);

  return last === undefined ? round.answerAt : Math.max(round.answerAt, last.at + pace.settle);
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
  const moments = [round.appeared ? null : round.appearsAt, releaseAt(round), round.answerAt === null ? round.heardAt + silenceMs : null].filter((moment) => moment !== null);

  return moments.length === 0 ? null : Math.min(...moments);
}
