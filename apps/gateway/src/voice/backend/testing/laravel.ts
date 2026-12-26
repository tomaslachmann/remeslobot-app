import { createHmac } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { example, readContract } from './contract.ts';

export type Reply = { status: number; body?: unknown } | 'drop' | 'hang' | { stuck: number };
type Received = { path: string; timestamp: string; signature: string; body: string };

export const { secret } = readContract('signatures/voice-request.json') as { secret: string };

/**
 * Falešný Laravel pro `/internal/phone/*`: podpis ověřuje jako skutečný a odpovídá podle `replies`,
 * poslední odpověď opakuje. Skutečný HTTP server, aby klient prošel i sítí a časovým limitem.
 */
export async function fakeLaravel(...replies: Reply[]) {
  const received: Received[] = [];
  const server = createServer(async (req, res) => {
    const chunks: Buffer[] = [];
    for await (const chunk of req) chunks.push(chunk as Buffer);
    const body = Buffer.concat(chunks).toString('utf8');
    const path = req.url ?? '';
    const timestamp = String(req.headers['x-voice-timestamp']);
    const signature = String(req.headers['x-voice-signature']);
    received.push({ path, timestamp, signature, body });

    const expected = createHmac('sha256', secret).update(`${timestamp}\n${req.method}\n${path}\n${body}`).digest('hex');
    const answer: Reply = signature === expected
      ? replies[Math.min(received.length, replies.length) - 1]!
      : { status: 401, body: example('error', 'unauthorized') };
    if (answer === 'drop') return void req.socket.destroy();
    if (answer === 'hang') return;
    // Hlavičky odejdou, tělo se zasekne.
    if ('stuck' in answer) return void res.writeHead(answer.stuck).write('{');
    res.writeHead(answer.status, { 'content-type': 'application/json' });
    res.end(answer.body === undefined ? undefined : typeof answer.body === 'string' ? answer.body : JSON.stringify(answer.body));
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');

  return {
    // Adresa má cestu jako API_URL služby; interní endpointy pod ní nejsou.
    url: `http://127.0.0.1:${(server.address() as AddressInfo).port}/api`,
    received,
    close: () => { server.closeAllConnections(); server.close(); },
  };
}
