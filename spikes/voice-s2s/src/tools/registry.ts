// Registr mockovaných nástrojů po sadách (`?tools=`): `inquiry` (výchozí, nová poptávka) a `customer`
// (navíc úpravy vlastní zakázky, názvy podle produktových nástrojů režimu zákazník). Sada `backend` (#1006)
// mocky nemá: nástroje i instrukce dodá náš backend a volají se po HTTP (session/, backend/).
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { checkAvailability } from './check-availability/check-availability.ts';
import { askTradesman } from './ask-tradesman/ask-tradesman.ts';
import { backendSession, prepareBackendCall } from './backend/backend-session.ts';
import { relayCustomerNote } from './customer-note/relay-customer-note.ts';
import { endCall } from './end-call/end-call.ts';
import { listFreeSlots } from './free-slots/free-slots.ts';
import { holdAppointment } from './hold-appointment/hold-appointment.ts';
import { recordInquiry } from './record-inquiry/record-inquiry.ts';
import { DEFAULT_HANDOFF, type CallStart, type SessionContext, type ToolSession } from './session/tool-session.ts';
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

/** Sady, které nejsou mock: co připravit při /answer a jak se chovají během hovoru. */
const liveSets: Record<string, { prepare(start: CallStart): Promise<void>; open(context: SessionContext): ToolSession }> = {
  backend: { prepare: prepareBackendCall, open: backendSession },
};

/** Příprava sady před otevřením hovoru (backend: místnost volajícího, instrukce a nástroje). Mock sady nic. */
export const prepareToolSet = (name: string | null, start: CallStart): Promise<void> => liveSets[name ?? '']?.prepare(start) ?? Promise.resolve();

/** Sada nástrojů pro jeden hovor za jedním rozhraním: mock sada běží hned, `backend` po HTTP. */
export function openToolSession(name: string | null, context: SessionContext): ToolSession {
  const live = liveSets[name ?? ''];
  if (live !== undefined) return live.open(context);
  return {
    definitions: toolsFor(name), instructions: null, heard() {}, said() {}, close() {},
    run: async (tool, input) => runTool(tool, input, context),
    phrases: { opening: null, handoff: DEFAULT_HANDOFF },
    handOff: () => context.journal.write({ type: 'handoff', call: context.call, mode: context.mode, mock: true }),
  };
}

export function parseArguments(raw: unknown): Record<string, unknown> {
  if (typeof raw === 'object' && raw !== null) return raw as Record<string, unknown>;
  try {
    return JSON.parse(String(raw ?? '{}')) as Record<string, unknown>;
  } catch {
    return {};
  }
}
