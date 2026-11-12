// Detaily režimu voice (W8): VAD konec řeči → přepis → mozek do prvního textu → věty „řekni přesně“
// a doslovnost (WER slov mezi větou mozku a přepisem toho, co Realtime opravdu řekl).
import type { Row } from '../../../../../voice-latency/src/report/load.ts';
import { summarize } from '../../../../../voice-latency/src/report/stats.ts';
import { errorLines, toolLines } from '../common.ts';

export function voiceDetails(rows: readonly Row[]): string[] {
  const lines: string[] = [];
  for (const turn of rows.filter((row) => row.type === 'brain_turn')) {
    const stop = rows.find((row) => row.type === 'vad_stop' && row.item === turn.item);
    const heard = rows.find((row) => row.type === 'transcript_in' && row.item === turn.item);
    lines.push(
      `VAD konec → přepis ${stop && heard ? `${heard.at - stop.at} ms` : '–'}, ${turn.model} do prvního textu ${turn.first_text_ms ?? '–'} ms${turn.aborted ? ' (přerušeno)' : ''}`,
      `   slyšela: ${heard?.text ?? '–'}`,
    );
    for (const verbatim of rows.filter((row) => row.type === 'verbatim' && row.turn === turn.turn)) {
      lines.push(`   věta:    ${verbatim.intended}`, `   řekla:   ${verbatim.spoken}  [WER ${verbatim.wordErrorRate.toFixed(2)}${verbatim.exact ? ', doslova' : ''}]`);
    }
  }
  const wer = summarize(rows.filter((row) => row.type === 'verbatim').map((row) => row.wordErrorRate));
  lines.push(`doslovnost: WER medián ${wer.median?.toFixed(2) ?? '–'}, p90 ${wer.p90?.toFixed(2) ?? '–'} (n ${wer.n})`);
  return [...lines, ...toolLines(rows), ...errorLines(rows)];
}
