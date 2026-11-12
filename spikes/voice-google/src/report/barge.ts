// Skákání do řeči z deníku: čas do ticha (barge_in ze s2s) a falešná spuštění = Bára umlčena během věty,
// která ji zastavit nemá (krátké „Mhm.“ scénáře barge), nebo umlčena, aniž by volající mluvil.
import type { Row } from '../../../voice-latency/src/report/load.ts';

/** Věty, které Báru zastavit nemají (souhlas do řeči). */
const BACKCHANNELS = new Set(['Mhm.']);

export type BargeStats = { stopMs: number[]; falseTriggers: number; backchannels: number; flushes: number };

export function bargeOf(rows: readonly Row[]): BargeStats {
  const stopMs = rows.filter((row) => row.type === 'barge_in').map((row) => row.bara_stopped_at - row.onset_at);
  const truths = rows.filter((row) => row.type === 'truth');
  const flushes = rows.filter((row) => row.type === 'barge_flush');
  const during = (row: Row, from: number, to: number) => row.at >= from && row.at <= to + 1_500;
  const backchannelLines = truths.filter((row) => BACKCHANNELS.has(row.text));
  const onBackchannel = flushes.filter((flush) => backchannelLines.some((line) => during(flush, line.speech_start_at, line.speech_end_at)));
  const withoutSpeech = flushes.filter((flush) => !truths.some((line) => during(flush, line.speech_start_at, line.speech_end_at)));
  return { stopMs, falseTriggers: onBackchannel.length + withoutSpeech.length, backchannels: backchannelLines.length, flushes: flushes.length };
}
