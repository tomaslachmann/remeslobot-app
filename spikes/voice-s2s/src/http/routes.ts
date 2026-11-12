// HTTP webhooky Vonage: /answer?mode=… (NCCO), /event, /recording (stažení nahrávky), /health.
import type { IncomingMessage, ServerResponse } from 'node:http';
import { maskNumber, type Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { downloadRecording } from '../../../voice-latency/src/vonage/recording.ts';
import { settings } from '../config/settings.ts';
import { CALL_OPTIONS } from '../modes/mode.ts';
import { voiceModeNamed } from '../modes/registry.ts';
import { answerNcco } from '../vonage/ncco.ts';

type Payload = Record<string, unknown>;

async function payload(request: IncomingMessage, url: URL): Promise<Payload> {
  const query = Object.fromEntries(url.searchParams);
  if (request.method === 'GET') return query;
  let body = '';
  for await (const chunk of request) body += chunk;
  try {
    return { ...query, ...(JSON.parse(body) as Payload) };
  } catch {
    return { ...query, raw: body.slice(0, 500) };
  }
}

const redact = (data: Payload): Payload => ({ ...data, from: maskNumber(data.from), to: maskNumber(data.to) });

export function routes(journal: Journal) {
  return async (request: IncomingMessage, response: ServerResponse): Promise<void> => {
    const url = new URL(request.url ?? '/', 'http://localhost');
    const data = await payload(request, url);
    if (url.pathname === '/answer') {
      const host = settings.publicHost || request.headers['x-forwarded-host']?.toString() || request.headers.host || '';
      const call = String(data.uuid ?? '');
      const mode = voiceModeNamed(url.searchParams.get('mode') ?? settings.mode).name;
      const options = Object.fromEntries(CALL_OPTIONS.flatMap((name) => (url.searchParams.get(name) ? [[name, url.searchParams.get(name)!]] : [])));
      journal.write({ type: 'answer', call, conversation: data.conversation_uuid, host, mode, ...options, from: maskNumber(data.from) });
      response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify(answerNcco(host, call, mode, options)));
      return;
    }
    if (url.pathname === '/event') {
      journal.write({ type: 'vonage_event', ...redact(data) });
      response.writeHead(204).end();
      return;
    }
    if (url.pathname === '/recording') {
      journal.write({ type: 'recording_ready', ...redact(data) });
      response.writeHead(204).end();
      const name = String(data.conversation_uuid ?? data.recording_uuid ?? Date.now());
      downloadRecording(String(data.recording_url ?? ''), name).then(
        (file) => journal.write({ type: 'recording', conversation: data.conversation_uuid, file }),
        (error: Error) => journal.write({ type: 'recording_error', conversation: data.conversation_uuid, reason: error.message }),
      );
      return;
    }
    if (url.pathname === '/health') {
      response.writeHead(200, { 'content-type': 'text/plain' }).end('ok');
      return;
    }
    response.writeHead(404).end();
  };
}
