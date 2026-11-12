// HTTP webhooky: /answer s režimy tohoto spiku (registr s2s je uvnitř jeho routes a měnit ho nesmíme),
// ostatní (/event, /recording, /health) beze změny přes routes ze s2s.
import type { IncomingMessage, ServerResponse } from 'node:http';
import { maskNumber, type Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { prepareCall } from '../../../voice-s2s/src/call/call.ts';
import { rememberCall } from '../../../voice-s2s/src/call/pending-calls.ts';
import { profileFor } from '../../../voice-s2s/src/callers/profiles.ts';
import { settings } from '../../../voice-s2s/src/config/settings.ts';
import { routes as s2sRoutes } from '../../../voice-s2s/src/http/routes.ts';
import { CALL_OPTIONS } from '../../../voice-s2s/src/modes/mode.ts';
import { answerNcco } from '../../../voice-s2s/src/vonage/ncco.ts';
import { voiceModeNamed } from '../modes/registry.ts';

async function body(request: IncomingMessage): Promise<Record<string, unknown>> {
  if (request.method === 'GET') return {};
  let raw = '';
  for await (const chunk of request) raw += chunk;
  try {
    return JSON.parse(raw) as Record<string, unknown>;
  } catch {
    return {};
  }
}

export function routes(journal: Journal) {
  const others = s2sRoutes(journal);
  return async (request: IncomingMessage, response: ServerResponse): Promise<void> => {
    const url = new URL(request.url ?? '/', 'http://localhost');
    if (url.pathname !== '/answer') return others(request, response);
    const data = { ...Object.fromEntries(url.searchParams), ...(await body(request)) };
    const host = settings.publicHost || request.headers['x-forwarded-host']?.toString() || request.headers.host || '';
    const call = String(data.uuid ?? '');
    const mode = voiceModeNamed(url.searchParams.get('mode') ?? settings.mode);
    const options: Record<string, string> = Object.fromEntries(CALL_OPTIONS.flatMap((name) => (url.searchParams.get(name) ? [[name, url.searchParams.get(name)!]] : [])));
    const profile = profileFor(data.from);
    const prepared = options.prewarm === '0' ? null : prepareCall({ call, mode, journal, options, profile });
    rememberCall(call, { profile, prepared });
    journal.write({ type: 'answer', call, conversation: data.conversation_uuid, host, mode: mode.name, ...options, from: maskNumber(data.from), profile: profile !== null });
    response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify(answerNcco(host, call, mode.name, options)));
  };
}
