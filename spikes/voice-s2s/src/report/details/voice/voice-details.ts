// Detaily režimu voice: VAD konec řeči → přepis → Haiku → response.create → první zvuk a doslovnost
// (WER slov mezi textem Haiku a přepisem toho, co Realtime opravdu řekl).
import type { Row } from '../../../../../voice-latency/src/report/load.ts';
import { summarize } from '../../../../../voice-latency/src/report/stats.ts';
import { errorLines, toolLines } from '../common.ts';

export function voiceDetails(rows: readonly Row[]): string[] {
  const lines: string[] = [];
  const starts = rows.filter((row) => row.type === 'bara_segment_start').map((row) => row.start_at as number);
  for (const backend of rows.filter((row) => row.type === 'backend')) {
    const stop = rows.find((row) => row.type === 'vad_stop' && row.item === backend.item);
    const firstAudio = starts.find((at) => at >= (backend.sent_at ?? Number.POSITIVE_INFINITY));
    const verbatim = rows.find((row) => row.type === 'verbatim' && row.turn === backend.turn);
    lines.push(
      `VAD konec → přepis ${stop ? `${backend.transcript_at - stop.at} ms` : '–'}, Haiku ${backend.done_at - backend.transcript_at} ms, ` +
        `response.create → zvuk ${firstAudio === undefined ? '–' : `${firstAudio - backend.sent_at} ms`}` +
        `${backend.superseded ? ' (zahozeno)' : ''}`,
      `   slyšela: ${backend.transcript.split('\n').at(-1)}`,
      `   Haiku:   ${backend.text}`,
      `   řekla:   ${verbatim?.spoken ?? '–'}${verbatim ? `  [WER ${verbatim.wordErrorRate.toFixed(2)}${verbatim.exact ? ', doslova' : ''}]` : ''}`,
    );
  }
  const wer = summarize(rows.filter((row) => row.type === 'verbatim').map((row) => row.wordErrorRate));
  lines.push(`doslovnost: WER medián ${wer.median?.toFixed(2) ?? '–'}, p90 ${wer.p90?.toFixed(2) ?? '–'} (n ${wer.n})`);
  return [...lines, ...toolLines(rows), ...errorLines(rows)];
}
