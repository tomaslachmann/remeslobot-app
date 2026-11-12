// Registr mockovaných nástrojů po sadách (`?tools=`): `inquiry` (výchozí, nová poptávka) a `customer`
// (navíc úpravy vlastní zakázky, názvy podle produktových nástrojů režimu zákazník).
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { checkAvailability } from './check-availability/check-availability.ts';
import { askTradesman } from './ask-tradesman/ask-tradesman.ts';
import { relayCustomerNote } from './customer-note/relay-customer-note.ts';
import { endCall } from './end-call/end-call.ts';
import { listFreeSlots } from './free-slots/free-slots.ts';
import { holdAppointment } from './hold-appointment/hold-appointment.ts';
import { recordInquiry } from './record-inquiry/record-inquiry.ts';
import type { Tool, ToolContext, ToolResult } from './tool.ts';
import { listVisits } from './visits/visits.ts';

export const tools: readonly Tool[] = [recordInquiry, checkAvailability, endCall];

const toolSets: Record<string, readonly Tool[]> = {
  inquiry: tools,
  customer: [...tools, listVisits, listFreeSlots, holdAppointment, relayCustomerNote, askTradesman],
};

export function toolsFor(name: string | null): readonly Tool[] {
  const set = toolSets[name ?? 'inquiry'];
  if (set === undefined) throw new Error(`Neznámá sada nástrojů ${name} (${Object.keys(toolSets).join(', ')})`);
  return set;
}

/** Spustí nástroj podle jména a zapíše volání i výsledek do deníku. */
export function runTool(
  name: string,
  input: Record<string, unknown>,
  context: ToolContext & { journal: Journal; mode: string },
): ToolResult {
  const tool = toolSets.customer!.find((candidate) => candidate.name === name);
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
