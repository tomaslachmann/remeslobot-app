import type { IncomingMessage } from 'node:http';
import { log } from '../../../logging/logger.ts';
import { callJournal } from '../../calls/journal.ts';
import type { CallMedia } from '../../media/socket.ts';
import type { Call, Connected, Telephony } from '../telephony.ts';
import { rejection, type WebhookKeys } from './auth.ts';
import { vonageControl } from './control.ts';

type Options = WebhookKeys & {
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

/** `disconnected` tu není: u Vonage znamená zavřený WebSocket médií, ne konec hovoru. */
const terminal = new Set(['completed', 'failed', 'rejected', 'busy', 'timeout', 'cancelled', 'unanswered']);
/** Cesta k médiím platí minutu; bez připojení hovor zapomeneme. */
const connectTimeoutMs = 60_000;
/** Pojistka pro nedoručené `completed`: nejdelší spojení má u Vonage výchozí mez 2 hodiny. */
const lostEndMs = 125 * 60_000;

type ActiveCall = {
  journal: ReturnType<typeof callJournal>;
  end: () => void;
  /** Odpověď pro zopakované `answer`; po připojení médií už neplatí. */
  ncco?: string | undefined;
};

export function vonage(options: Options, connected: Connected): Telephony {
  const origin = new URL(options.origin);
  if (origin.protocol !== 'wss:' || origin.username || origin.password) throw new Error('VOICE_PUBLIC_ORIGIN musí být wss://.');
  const control = vonageControl(options.applicationId, options.privateKey);
  const calls = new Map<string, ActiveCall>();
  const seen = new Set<string>();

  return async (req, res, reserve) => {
    const finish = (status: number) => { res.writeHead(status).end(); };
    const reply = (ncco: string) => { res.writeHead(200, { 'content-type': 'application/json', 'cache-control': 'no-store' }).end(ncco); };
    if (req.method !== 'POST' || (req.url !== '/phone/answer' && req.url !== '/phone/event')) return finish(404);
    const raw = await read(req);
    if (!raw) return finish(413);
    const reason = rejection(req.headers.authorization, raw, options);
    if (reason) {
      log.warn('phone_webhook_rejected', { reason });
      return finish(401);
    }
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
    // Vonage po vypršení limitu zkusí answer znovu; dokud cesta není použitá, dostane tutéž.
    const repeated = calls.get(id)?.ncco;
    if (repeated) return reply(repeated);
    if (seen.has(id)) return finish(409);
    seen.add(id);
    const controller = new AbortController();
    const from = typeof data.from === 'string' && /^\d+$/.test(data.from) ? data.from : null;
    const journal = callJournal(from);
    const call: Call = { id, from, to: data.to, journal, ended: controller.signal, ...control(id, data.to, data.region_url) };
    const end = () => {
      if (!calls.delete(id)) return;
      clearTimeout(expire);
      controller.abort();
      journal.end();
      // Znovu doručený podepsaný požadavek nesmí získat novou cestu.
      setTimeout(() => seen.delete(id), 331_000).unref();
    };
    let expire = setTimeout(end, connectTimeoutMs).unref();
    const active: ActiveCall = { journal, end };
    calls.set(id, active);

    // TODO(#253): před rezervací zavolat /calls a respektovat answer=false.
    const path = reserve((media) => {
      if (call.ended.aborted) return media.close();
      clearTimeout(expire);
      active.ncco = undefined;
      call.ended.addEventListener('abort', media.close, { once: true });
      // Hovor bez médií u operátora běží dál (přepojení, výpadek). Automat to pozná z `media.signal`.
      media.signal.addEventListener('abort', () => {
        if (call.ended.aborted) return;
        journal.status('media_closed');
        expire = setTimeout(end, lostEndMs).unref();
      }, { once: true });
      options.record?.(media);
      return connected(call, media);
    });
    const endpoint = { type: 'websocket', uri: new URL(path, origin).href, 'content-type': 'audio/l16;rate=16000' };
    active.ncco = JSON.stringify([
      ...(options.record ? [{ action: 'talk', language: 'cs-CZ', text: 'Mluvíte s umělou inteligencí. Tento testovací hovor se nahrává.' }] : []),
      { action: 'connect', endpoint: [endpoint] },
    ]);
    reply(active.ncco);
  };
}
