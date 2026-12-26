import type { IncomingMessage } from 'node:http';
import { callJournal } from '../../calls/journal.ts';
import type { CallMedia } from '../../media/socket.ts';
import type { Call, Connected, Telephony } from '../telephony.ts';
import { verified, type WebhookKeys } from './auth.ts';
import { vonageControl } from './control.ts';

type Options = WebhookKeys & {
  applicationId: string;
  privateKey: string;
  origin: string;
  record?: ((media: CallMedia) => void) | undefined;
};

async function read(req: IncomingMessage) {
  const chunks: Buffer[] = [];
  let size = 0;
  for await (const chunk of req.iterator({ destroyOnReturn: false })) {
    size += chunk.length;
    if (size > 32_768) {
      req.resume();
      return null;
    }
    chunks.push(chunk);
  }
  return Buffer.concat(chunks);
}

const terminal = new Set(['completed', 'failed', 'rejected', 'busy', 'timeout', 'cancelled', 'unanswered', 'disconnected']);

export function vonage(options: Options, connected: Connected): Telephony {
  const origin = new URL(options.origin);
  if (origin.protocol !== 'wss:' || origin.username || origin.password) throw new Error('VOICE_PUBLIC_ORIGIN musí být wss://.');
  const control = vonageControl(options.applicationId, options.privateKey);
  const calls = new Map<string, { journal: ReturnType<typeof callJournal>; end: () => void }>();
  const seen = new Set<string>();

  return async (req, res, reserve) => {
    const finish = (status: number) => { res.writeHead(status).end(); };
    if (req.method !== 'POST' || (req.url !== '/phone/answer' && req.url !== '/phone/event')) return finish(404);
    const raw = await read(req);
    if (!raw) return finish(413);
    if (!verified(req.headers.authorization, raw, options)) return finish(401);
    let data: Record<string, unknown>;
    try {
      data = JSON.parse(raw.toString('utf8'));
    } catch {
      return finish(400);
    }
    const id = data?.uuid;
    if (typeof id !== 'string' || !/^[a-f0-9-]{32,36}$/i.test(id)) return finish(400);

    if (req.url === '/phone/event') {
      const current = calls.get(id);
      if (!current) return finish(204);
      const status = data.status;
      if (status === 'started' || status === 'ringing' || status === 'answered') current.journal.status(status);
      if (typeof status === 'string' && terminal.has(status)) {
        current.journal.status(status === 'completed' ? 'completed' : 'failed');
        current.end();
      }
      return finish(204);
    }

    if (typeof data.to !== 'string' || !/^[1-9]\d{6,14}$/.test(data.to)) return finish(400);
    if (seen.has(id)) return finish(409);
    seen.add(id);
    const controller = new AbortController();
    const from = typeof data.from === 'string' && /^\d+$/.test(data.from) ? data.from : null;
    const journal = callJournal(from);
    const call: Call = { id, from, to: data.to, journal, ended: controller.signal, ...control(id, data.to) };
    const end = () => {
      if (!calls.delete(id)) return;
      clearTimeout(expire);
      controller.abort();
      journal.end();
      // Znovu doručený podepsaný požadavek nesmí získat novou cestu.
      setTimeout(() => seen.delete(id), 331_000).unref();
    };
    const expire = setTimeout(end, 60_000).unref();
    calls.set(id, { journal, end });

    // TODO(#253): před rezervací zavolat /calls a respektovat answer=false.
    const path = reserve((media) => {
      if (call.ended.aborted) return media.close();
      clearTimeout(expire);
      call.ended.addEventListener('abort', media.close, { once: true });
      media.signal.addEventListener('abort', end, { once: true });
      options.record?.(media);
      connected(call, media);
    });
    const endpoint = { type: 'websocket', uri: new URL(path, origin).href, 'content-type': 'audio/l16;rate=16000' };
    res.writeHead(200, { 'content-type': 'application/json', 'cache-control': 'no-store' }).end(JSON.stringify([
      ...(options.record ? [{ action: 'talk', language: 'cs-CZ', text: 'Mluvíte s umělou inteligencí. Tento testovací hovor se nahrává.' }] : []),
      { action: 'connect', endpoint: [endpoint] },
    ]));
  };
}
