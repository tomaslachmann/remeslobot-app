// Latence volání nástrojů z deníku (#1006): doba volání (u sady `backend` HTTP tam a zpět a čas v backendu)
// a kdy po výsledku zazněl první další zvuk Báry. Řádky `tool_call` píše sada nástrojů.
import type { Row } from '../../../voice-latency/src/report/load.ts';

export type ToolTiming = {
  name: string;
  /** Odeslání → výsledek (včetně čekání na zápis promluvy). */
  callMs: number | null;
  /** HTTP tam a zpět. */
  httpMs: number | null;
  /** Čas uvnitř backendu (brána, rozhodnutí, akce). */
  backendMs: number | null;
  /** Výsledek → první další zvuk Báry. */
  nextSoundMs: number | null;
  isError: boolean;
  decision: string | null;
};

export function toolTimingsOf(rows: readonly Row[]): ToolTiming[] {
  const sounds = rows.filter((row) => row.type === 'bara_segment_start').map((row) => Number(row.start_at)).sort((a, b) => a - b);
  return rows
    .filter((row) => row.type === 'tool_call')
    .map((row) => {
      const next = sounds.find((at) => at >= row.at);
      return {
        name: String(row.name),
        callMs: typeof row.ms === 'number' ? row.ms : null,
        httpMs: typeof row.http_ms === 'number' ? row.http_ms : null,
        backendMs: typeof row.backend_ms === 'number' ? row.backend_ms : null,
        nextSoundMs: next === undefined ? null : next - row.at,
        isError: row.result?.is_error === true || row.result?.error !== undefined,
        decision: typeof row.result?.decision === 'string' ? row.result.decision : null,
      };
    });
}

/** Metriky nástrojů pro souhrn skupiny v report.ts. */
export const toolMetrics: { label: string; of(timing: ToolTiming): number | null }[] = [
  { label: 'nástroj: odeslání → výsledek', of: (timing) => timing.callMs },
  { label: 'nástroj: HTTP k backendu', of: (timing) => timing.httpMs },
  { label: 'nástroj: čas v backendu', of: (timing) => timing.backendMs },
  { label: 'nástroj: výsledek → další zvuk Báry', of: (timing) => timing.nextSoundMs },
];
