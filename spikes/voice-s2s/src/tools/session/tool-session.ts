// Sada nástrojů během jednoho hovoru (`?tools=`). Mock sady běží na našem serveru hned; sada `backend`
// volá po HTTP náš backend, proto je provedení asynchronní a sada může dodat i instrukce pro model
// a chtít vědět, co v hovoru zaznělo. Režim se podle sady nevětví, mluví jen s tímto rozhraním.
import type { Journal } from '../../../../voice-latency/src/metrics/journal.ts';
import type { Tool, ToolContext, ToolResult } from '../tool.ts';

export type ToolDefinition = Pick<Tool, 'name' | 'description' | 'parameters'>;

export type SessionContext = ToolContext & { journal: Journal; mode: string };

export type ToolSession = {
  readonly definitions: readonly ToolDefinition[];
  /** Instrukce pro model od sady (prompt a scénář z backendu); null = režim použije své. */
  readonly instructions: string | null;
  /** Hotová promluva volajícího. */
  heard(text: string): void;
  /** Věta, kterou Bára řekla. */
  said(text: string): void;
  run(name: string, input: Record<string, unknown>): Promise<ToolResult>;
  close(): void;
};

/** Co sada potřebuje připravit dřív, než se hovor otevře (už při /answer). */
export type CallStart = { call: string; callerNumber: string | null; journal: Journal };
