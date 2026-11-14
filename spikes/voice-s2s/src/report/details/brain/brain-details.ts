// Detaily režimu brain: přepisy v pořadí, volání nástrojů a výsledky. Sliby ceny nebo termínu, které
// nástroj nedal, se hledají čtením (porozumění dělá člověk nebo model, ne regex).
import type { Row } from '../../../../../voice-latency/src/report/load.ts';
import { errorLines } from '../common.ts';
import { usageLines } from './usage-lines.ts';

export function brainDetails(rows: readonly Row[]): string[] {
  const lines: string[] = [];
  for (const row of rows) {
    if (row.type === 'transcript_in') lines.push(`volající (gpt-transcribe): ${row.text}`);
    if (row.type === 'transcript_out') lines.push(`Bára: ${row.text}`);
    if (row.type === 'tool_call') lines.push(`  → ${row.name} ${JSON.stringify(row.input)}${typeof row.ms === 'number' ? ` [${row.ms} ms, backend ${row.backend_ms ?? '–'} ms${row.result?.decision ? `, ${row.result.decision}` : ''}${row.result?.is_error ? ', chyba' : ''}]` : ''}`);
    if (row.type === 'tool_call' && typeof row.result?.text === 'string') lines.push(`    ← ${row.result.text.slice(0, 200)}`);
    if (row.type === 'barge_flush') lines.push(`  ✂ zahozeno ${row.dropped_ms} ms zvuku, truncate na ${row.played_ms} ms`);
  }
  const usage = rows.filter((row) => row.type === 'response_done');
  const latency = usage.length;
  lines.push(`odpovědí: ${latency}, z toho zrušených: ${usage.filter((row) => row.status === 'cancelled').length}`);
  return [...lines, ...usageLines(rows), ...errorLines(rows)];
}
