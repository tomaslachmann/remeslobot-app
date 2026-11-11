// Registr mockovaných nástrojů; stejné nástroje dostává backend Haiku (režimy live a voice) i Realtime (brain).
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { checkAvailability } from './check-availability/check-availability.ts';
import { endCall } from './end-call/end-call.ts';
import { recordInquiry } from './record-inquiry/record-inquiry.ts';
import type { Tool, ToolContext, ToolResult } from './tool.ts';

export const tools: readonly Tool[] = [recordInquiry, checkAvailability, endCall];

/** Spustí nástroj podle jména a zapíše volání i výsledek do deníku. */
export function runTool(
  name: string,
  input: Record<string, unknown>,
  context: ToolContext & { journal: Journal; mode: string },
): ToolResult {
  const tool = tools.find((candidate) => candidate.name === name);
  const result = tool === undefined ? { error: `neznámý nástroj ${name}` } : tool.run(input, context);
  context.journal.write({ type: 'tool_call', call: context.call, mode: context.mode, name, input, result });
  return result;
}

export function parseArguments(raw: unknown): Record<string, unknown> {
  if (typeof raw === 'object' && raw !== null) return raw as Record<string, unknown>;
  try {
    return JSON.parse(String(raw ?? '{}')) as Record<string, unknown>;
  } catch {
    return {};
  }
}
