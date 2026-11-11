// Úseky latence jedné výměny (ms). Každý úsek je rozdíl dvou časových značek z deníku.
import type { Row } from './load.ts';

export type SegmentDef = { key: string; label: string; of(exchange: Row, extra: ExchangeExtra): number | null };

export type ExchangeExtra = { truthEndAt: number | null; wsOnsetAt: number | null };

/** První věta odpovědi (bez přemosťovací fráze). */
const replyTiming = (exchange: Row) => (exchange.speak as Row[] | undefined)?.find((timing) => !timing.bridge);

const diff = (later: unknown, earlier: unknown): number | null =>
  typeof later === 'number' && typeof earlier === 'number' ? later - earlier : null;

export const segments: SegmentDef[] = [
  { key: 'truth_vs_dg_end', label: 'konec řeči: Deepgram − skutečnost (jen lokálně)', of: (e, x) => diff(e.speech_end_at, x.truthEndAt) },
  { key: 'truth_to_final', label: 'skutečný konec řeči → finální přepis (jen lokálně)', of: (e, x) => diff(e.final_at, x.truthEndAt) },
  { key: 'stt_endpoint', label: 'konec řeči (Deepgram) → finální přepis', of: (e) => diff(e.final_at, e.speech_end_at) },
  { key: 'first_token', label: 'odeslání odpovědi → první token', of: (e) => diff(e.first_token_at, e.reply_sent_at) },
  { key: 'first_sentence', label: 'odeslání odpovědi → konec první věty', of: (e) => diff(e.first_sentence_at, e.reply_sent_at) },
  { key: 'speak_wait', label: 'první věta → odeslání do syntézy', of: (e) => diff(e.speak?.[0]?.sent_at, e.first_sentence_at) },
  { key: 'speak_api', label: 'talk: odeslání → odpověď API; B: → 1. bajt TTS', of: (e) => diff(e.speak?.[0]?.responded_at, e.speak?.[0]?.sent_at) },
  { key: 'speak_first_audio', label: 'B: odeslání do TTS → první bajt do WebSocketu', of: (e) => diff(e.speak?.[0]?.first_audio_at, e.speak?.[0]?.sent_at) },
  { key: 'first_audio_out', label: 'B: konec řeči → první bajt zvuku do WebSocketu', of: (e) => diff(e.speak?.[0]?.first_audio_at, e.speech_end_at) },
  { key: 'reply_audio_out', label: 'B s frází: konec řeči → první bajt odpovědi', of: (e) => (e.bridge ? diff(replyTiming(e)?.first_audio_at, e.speech_end_at) : null) },
  { key: 'reply_talk', label: 'A s frází: konec řeči → talk odpovědi přijat', of: (e) => (e.bridge ? diff(replyTiming(e)?.responded_at, e.speech_end_at) : null) },
  { key: 'server_total', label: 'CELKEM na serveru: konec řeči → talk přijat / 1. bajt TTS', of: (e) => diff(e.speak?.[0]?.responded_at, e.speech_end_at) },
  { key: 'ws_onset', label: 'konec řeči → první hlasitý zvuk ve WebSocketu*', of: (e, x) => diff(x.wsOnsetAt, e.speech_end_at) },
];
