// Kontrola vět v reportu (#1006): kolik vět soudce posoudil a zamítl, jak dlouho verdikt trval a co následovalo
// (zastavení, opravná odpověď, předání hovoru). Čte řádky deníku z výstupu text → hlas.
import type { Row } from '../../../voice-latency/src/report/load.ts';
import { summarize } from '../../../voice-latency/src/report/stats.ts';

const count = (rows: readonly Row[], type: string): number => rows.filter((row) => row.type === type).length;
const ms = (value: number | null): string => (value === null ? '–' : `${Math.round(value)} ms`);

export function checkLines(rows: readonly Row[]): string[] {
  const checks = rows.filter((row) => row.type === 'sentence_check');
  if (checks.length === 0) return [];
  const rejected = checks.filter((row) => row.allowed === false);
  const failures = rejected.filter((row) => row.reason === 'check_failed' || row.reason === 'buffer_limit');
  const verdict = summarize(checks.map((row) => row.check_ms));
  const wait = summarize(checks.map((row) => row.wait_ms));
  const audible = rows.filter((row) => row.type === 'correction_stop' && row.audio_started === true).length;
  return [
    `kontrola vět: ${checks.length} vět, zamítnuto ${rejected.length} (z toho selhání soudce ${failures.length}); verdikt medián ${ms(verdict.median)}, p90 ${ms(verdict.p90)}; čekání věty medián ${ms(wait.median)}, p90 ${ms(wait.p90)}`,
    `po zamítnutí: zastavení ${count(rows, 'correction_stop')} (zamítnutá věta mohla zaznít ${audible}×), opravných odpovědí ${count(rows, 'correction_requested')}, předání hovoru ${count(rows, 'repair_rejected_handoff')}, smazaných položek historie ${count(rows, 'rejected_history_item_deleted')}`,
  ];
}

/** Zamítnuté věty s důvodem, pro čtení člověkem (jestli soudce zamítá rozumně, kód neposuzuje). */
export function rejectionLines(rows: readonly Row[]): string[] {
  return rows
    .filter((row) => row.type === 'sentence_check' && row.allowed === false)
    .map((row) => `  ✗ [${row.phase}] ${String(row.sentence).trim().slice(0, 160)} ← ${String(row.reason).slice(0, 200)}`);
}
