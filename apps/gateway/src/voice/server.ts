import { once } from 'node:events';
import { createServer, type IncomingMessage, type ServerResponse } from 'node:http';
import { heardSentence, type ApiClient } from '@remeslobot/contracts';
import { identifyWith } from '../conversation/identify.ts';
import { bytesPerSecond, waveHeader, type SpeechSynthesizer } from './speech.ts';

const route = /^\/companies\/([a-f0-9-]{36})\/speech\/([1-9]\d*)\/([a-f0-9-]{36})\.wav$/i;
const maxText = 2000;
const maxSeconds = 120;

/** Jeden proces voice v pilotu. Denní rozpočet v paměti se po restartu obnoví. */
export function voiceServer(api: ApiClient, synthesize: SpeechSynthesizer, dailySeconds = 600) {
  const identify = identifyWith(api);
  const playing = new Set<string>();
  const spent = new Map<string, number>();
  let day = '';
  async function serve(req: IncomingMessage, res: ServerResponse) {
    res.setHeader('Cache-Control', 'private, no-store');
    const end = (status: number) => { res.writeHead(status).end(); };
    if (req.method === 'GET' && req.url === '/health') return end(200);
    const match = route.exec(req.url ?? '');
    if (req.method !== 'GET' || !match) return end(404);
    const company = match[1]!;
    const seq = Number(match[2]);
    if (!Number.isSafeInteger(seq)) return end(400);
    const authorization = req.headers.authorization;
    if (!authorization?.startsWith('Bearer ')) return end(401);
    const cancel = new AbortController();
    res.once('close', () => cancel.abort());
    const signal = AbortSignal.any([cancel.signal, AbortSignal.timeout(135_000)]);
    const identity = await identify(authorization, company);
    if ('refused' in identity) return end(identity.refused);
    const { user } = identity;
    if (playing.has(user)) return end(429);
    playing.add(user);
    let bytes = 0;
    try {
      const today = new Date().toISOString().slice(0, 10);
      if (today !== day) { spent.clear(); day = today; }
      const remaining = dailySeconds * bytesPerSecond - (spent.get(user) ?? 0);
      if (remaining <= 0) return end(429);
      const options = { headers: { Authorization: authorization }, signal: AbortSignal.any([signal, AbortSignal.timeout(5000)]), redirect: 'error' as const };
      // Oba dotazy běží pod tokenem řemeslníka. Z telefonu nikdy nepřichází text pro Google.
      const [page, membership] = await Promise.all([
        api.GET('/companies/{company}/conversation/entries', { ...options, params: { path: { company }, query: { after_seq: seq - 1, limit: 1 } } }),
        api.GET('/companies/{company}', { ...options, params: { path: { company } } }),
      ]);
      const entry = page.data?.entries[0];
      if (!entry || entry.id !== match[3] || entry.seq !== seq || entry.kind !== 'text_assistant' ||
        entry.author !== 'assistant' || !entry.text || entry.block || entry.proposal_id) return end(404);
      if (membership.data?.assistant.name !== 'Bára') return end(409);
      const text = heardSentence(entry.text);
      if (!text || text.length > maxText) return end(422);
      signal.throwIfAborted();
      for await (const frame of synthesize({ text, voice: 'Kore', signal })) {
        if (!frame.length) continue;
        signal.throwIfAborted();
        const first = bytes === 0;
        bytes += frame.length;
        if (bytes > Math.min(remaining, maxSeconds * bytesPerSecond)) throw new Error('Dosažen limit zvuku.');
        if (first) {
          res.writeHead(200, { 'Content-Type': 'audio/wav', 'X-Accel-Buffering': 'no', 'Accept-Ranges': 'none' });
          res.write(waveHeader());
        }
        if (!res.write(frame)) await once(res, 'drain', { signal });
      }
      if (!bytes) return end(502);
      res.end();
    } finally {
      playing.delete(user);
      if (bytes) {
        spent.set(user, (spent.get(user) ?? 0) + bytes);
        console.info(JSON.stringify({ event: 'speech', seconds: bytes / bytesPerSecond, complete: res.writableEnded }));
      }
    }
  }

  return createServer((req, res) => {
    void serve(req, res).catch(() => {
      if (res.destroyed) return;
      if (res.headersSent) res.destroy();
      else res.writeHead(502).end();
    });
  });
}
