// Výměny jednoho hovoru z deníku: promluva volajícího (lokálně `truth`, po telefonu skupina `caller_speech`)
// a úseky řeči Báry, které začaly po jejím konci a před další promluvou.
import type { Row } from '../../../voice-latency/src/report/load.ts';

export type Utterance = { n: number; text: string | null; startAt: number; endAt: number; barge: boolean };
export type Segment = { label: string; startAt: number; endAt: number; flushed: boolean };
export type Turn = {
  utterance: Utterance;
  segments: Segment[];
  firstSoundMs: number | null;
  firstBridgeMs: number | null;
  firstContentMs: number | null;
  /** GPT-Live mluví, aniž by čekal na backend nebo měl jeho výsledek. */
  firstSelfMs: number | null;
  /** První událost odpovědi od OpenAI (Realtime `response.created`, GPT-Live první text Báry). */
  firstEventMs: number | null;
  /** Na promluvu Bára volala nástroj (time to first audio u nástrojů zvlášť). */
  toolCalled: boolean;
};

/** Značky zvuku s obsahem od mozku (Haiku přes GPT-Live, Realtime sám, Realtime doslova po Haiku). */
export const CONTENT_LABELS = new Set(['content', 'model', 'verbatim']);

/** Řádky deníku, které značí první reakci modelu na promluvu. */
const RESPONSE_EVENTS = new Set(['response_created', 'transcript_out']);

export function utterancesOf(rows: readonly Row[], segments: readonly Segment[]): Utterance[] {
  const truths = rows.filter((row) => row.type === 'truth');
  if (truths.length > 0) {
    return truths.map((row) => ({ n: row.n, text: row.text, startAt: row.speech_start_at, endAt: row.speech_end_at, barge: row.barge }));
  }
  // Po telefonu: úseky řeči volajícího bez nástupu Báry mezi nimi patří k jedné promluvě.
  const speech = rows.filter((row) => row.type === 'caller_speech').sort((a, b) => a.start_at - b.start_at);
  const utterances: Utterance[] = [];
  for (const part of speech) {
    const last = utterances.at(-1);
    const baraBetween = last !== undefined && segments.some((segment) => segment.startAt > last.endAt && segment.startAt < part.start_at);
    if (last !== undefined && !baraBetween) last.endAt = part.end_at;
    else {
      const playing = segments.some((segment) => segment.startAt < part.start_at && segment.endAt > part.start_at);
      utterances.push({ n: utterances.length + 1, text: null, startAt: part.start_at, endAt: part.end_at, barge: playing });
    }
  }
  return utterances;
}

export function segmentsOf(rows: readonly Row[]): Segment[] {
  return rows
    .filter((row) => row.type === 'bara_segment')
    .map((row) => ({ label: row.label, startAt: row.start_at, endAt: row.end_at, flushed: row.flushed !== undefined }))
    .sort((a, b) => a.startAt - b.startAt);
}

export function turnsOf(rows: readonly Row[]): Turn[] {
  const segments = segmentsOf(rows);
  const utterances = utterancesOf(rows, segments);
  const toolCalls = rows.filter((row) => row.type === 'tool_call').map((row) => row.at);
  const events = rows.filter((row) => RESPONSE_EVENTS.has(row.type)).map((row) => row.at);
  return utterances.map((utterance, index) => {
    const nextStart = utterances[index + 1]?.startAt ?? Number.POSITIVE_INFINITY;
    const own = segments.filter((segment) => segment.startAt >= utterance.endAt && segment.startAt < nextStart);
    const after = (predicate: (segment: Segment) => boolean) => {
      const found = own.find(predicate);
      return found === undefined ? null : found.startAt - utterance.endAt;
    };
    return {
      utterance,
      segments: own,
      firstSoundMs: after(() => true),
      firstBridgeMs: after((segment) => segment.label === 'bridge'),
      firstContentMs: after((segment) => CONTENT_LABELS.has(segment.label)),
      firstSelfMs: after((segment) => segment.label === 'self'),
      toolCalled: toolCalls.some((at) => at >= utterance.endAt && at < nextStart),
      firstEventMs: ((at) => (at === undefined ? null : at - utterance.endAt))(events.find((at) => at >= utterance.endAt && at < nextStart)),
    };
  });
}
