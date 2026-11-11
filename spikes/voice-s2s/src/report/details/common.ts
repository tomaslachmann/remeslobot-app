// Řádky detailů společné všem režimům: volání nástrojů a chyby.
import type { Row } from '../../../../voice-latency/src/report/load.ts';

/** Volání nástrojů (společné všem režimům). */
export const toolLines = (rows: readonly Row[]): string[] =>
  rows
    .filter((row) => row.type === 'tool_call')
    .map((row) => `nástroj ${row.name} ${JSON.stringify(row.input)}`);

/** Chyby z OpenAI a backendu. */
export const errorLines = (rows: readonly Row[]): string[] =>
  rows
    .filter((row) => ['openai_error', 'backend_error'].includes(row.type) || (row.type === 'openai_event' && String(row.event).includes('"error"')))
    .map((row) => `CHYBA ${row.type}: ${String(row.reason ?? row.event).slice(0, 300)}`);
