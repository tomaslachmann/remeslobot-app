// Hovory mezi /answer a připojením WebSocketu od Vonage. Profil volajícího zůstává tady (číslo do URL
// socketu nedáváme); s prewarm je hovor rovnou připravený (session OpenAI běží, pozdrav čeká ve frontě).
import type { CallerProfile } from '../callers/profiles.ts';
import type { PreparedCall } from './call.ts';

export type PendingCall = { profile: CallerProfile | null; callerNumber: string | null; prepared: PreparedCall | null };

/** Když se WebSocket do minuty nepřipojí, připravený hovor zavřeme. */
const PENDING_TTL_MS = 60_000;
const pending = new Map<string, PendingCall>();

export function rememberCall(call: string, entry: PendingCall): void {
  pending.set(call, entry);
  setTimeout(() => {
    if (pending.get(call) !== entry) return;
    pending.delete(call);
    entry.prepared?.abandon();
  }, PENDING_TTL_MS).unref();
}

export function takeCall(call: string): PendingCall | null {
  const entry = pending.get(call) ?? null;
  pending.delete(call);
  return entry;
}
