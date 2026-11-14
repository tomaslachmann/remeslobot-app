// HTTP k dočasným interním endpointům backendu (#1006): `POST {VOICE_BACKEND_URL}/calls…`. Jen místní síť,
// bez podpisu; produkční kontrakt s HMAC staví #45. Každé volání měří dobu tam a zpět.
import type { Journal } from '../../../../voice-latency/src/metrics/journal.ts';

const base = () => process.env.VOICE_BACKEND_URL ?? 'http://127.0.0.1:8001/api/internal/phone';
const TIMEOUT_MS = Number(process.env.VOICE_BACKEND_TIMEOUT_MS ?? 6_000);

export type BackendReply = { ok: boolean; status: number; body: Record<string, unknown>; ms: number; sentAt: number };

export async function backendPost(path: string, body: Record<string, unknown>, log: { journal: Journal; call: string; kind: string }): Promise<BackendReply> {
  const sentAt = Date.now();
  let reply: BackendReply;
  try {
    const response = await fetch(`${base()}${path}`, {
      method: 'POST',
      headers: { 'content-type': 'application/json', accept: 'application/json' },
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    const parsed = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    reply = { ok: response.ok, status: response.status, body: parsed, ms: Date.now() - sentAt, sentAt };
  } catch (error) {
    reply = { ok: false, status: 0, body: { message: (error as Error).message }, ms: Date.now() - sentAt, sentAt };
  }
  log.journal.write({ type: 'backend_call', call: log.call, kind: log.kind, status: reply.status, ms: reply.ms, backend_ms: reply.body.backend_ms ?? null, ...(reply.ok ? {} : { reason: String(reply.body.message ?? '').slice(0, 300) }) });
  return reply;
}

export const callPath = (call: string, rest = ''): string => `/calls/${encodeURIComponent(call)}${rest}`;
