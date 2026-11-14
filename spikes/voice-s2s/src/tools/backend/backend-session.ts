// Sada `tools=backend` (#1006): model hlasové vrstvy volá naše nástroje v backendu pod bránou nástrojů.
// Backend při začátku hovoru vrátí instrukce (vrstvy tahu režimu zákazník se scénářem a místností
// volajícího) a definice nástrojů; promluvy volajícího a věty Báry se zapisují do místnosti volajícího.
// Zápisy jdou v pořadí jednou frontou a volání nástroje na ni počká, aby backend promluvu znal dřív.
import { endCall } from '../end-call/end-call.ts';
import type { CallStart, SessionContext, ToolDefinition, ToolSession } from '../session/tool-session.ts';
import type { Tool, ToolResult } from '../tool.ts';
import { backendPost, callPath } from './backend-client.ts';
import { phoneBrief } from './phone-brief.ts';

type Brief = { instructions: string; tools: ToolDefinition[]; opening: string | null; handoff: string | null };

/** Nástroje, které patří hlasové vrstvě a backend je nezná (zavěšení). */
const local: readonly Tool[] = [endCall];
const briefs = new Map<string, Brief>();

export async function prepareBackendCall({ call, callerNumber, journal }: CallStart): Promise<void> {
  const reply = await backendPost('/calls', { call_id: call, from: callerNumber }, { journal, call, kind: 'open' });
  if (!reply.ok || typeof reply.body.instructions !== 'string') throw new Error(`Backend hovor neotevřel (HTTP ${reply.status})`);
  const phrase = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null);
  briefs.set(call, { instructions: reply.body.instructions, tools: reply.body.tools as ToolDefinition[], opening: phrase(reply.body.opening), handoff: phrase(reply.body.handoff) });
}

export function backendSession(context: SessionContext): ToolSession {
  const { call, journal, mode } = context;
  const brief = briefs.get(call);
  if (brief === undefined) throw new Error('Sada backend chce hovor otevřený přes /answer');
  briefs.delete(call);
  const log = (kind: string) => ({ journal, call, kind });
  let queue: Promise<unknown> = Promise.resolve();
  let seq = 0;
  const record = (kind: string, path: string, text: string): void => {
    if (text.trim() === '') return;
    const body = { seq: ++seq, text };
    queue = queue.then(() => backendPost(callPath(call, path), body, log(kind)));
  };

  return {
    definitions: [...brief.tools, ...local],
    instructions: `${brief.instructions}${phoneBrief}`,
    phrases: { opening: brief.opening, handoff: brief.handoff },
    handOff() {
      queue = queue.then(() => backendPost(callPath(call, '/handoff'), {}, log('handoff')));
    },
    heard: (text) => record('heard', '/utterances', text),
    said: (text) => record('said', '/sentences', text),
    async run(name, input): Promise<ToolResult> {
      const startedAt = Date.now();
      const own = local.find((tool) => tool.name === name);
      if (own !== undefined) {
        const result = own.run(input, context);
        journal.write({ type: 'tool_call', call, mode, name, input, result, ms: 0 });
        return result;
      }
      await queue;
      const waitedMs = Date.now() - startedAt;
      const reply = await backendPost(callPath(call, `/tools/${encodeURIComponent(name)}`), { tool_call_id: `${call}:${++seq}`, input }, log('tool'));
      const result: ToolResult = reply.ok
        ? { text: reply.body.text, is_error: reply.body.is_error, decision: reply.body.decision }
        : { text: 'Nástroj teď není dostupný. Pokračuj bez něj a řekni, že to řekne řemeslník.', is_error: true };
      journal.write({ type: 'tool_call', call, mode, name, input, result, ms: Date.now() - startedAt, waited_ms: waitedMs, http_ms: reply.ms, backend_ms: reply.body.backend_ms ?? null, sent_at: reply.sentAt });
      return result;
    },
    close() {
      queue = queue.then(() => backendPost(callPath(call, '/end'), {}, log('end')));
    },
  };
}
