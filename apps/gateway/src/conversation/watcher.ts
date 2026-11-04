// Hygiena spojení aplikací (#219, review S2). Ping/pong: spojení, které na ping do dalšího
// úderu neodpoví, gateway ukončí (`terminate()`), aby relé neposílalo do mrtvého spojení.
// Opakované ověření: gateway se periodicky znovu zeptá API (`GET /me`) a spojení uživatele,
// který se odhlásil nebo už není členem firmy, zavře. Ověřuje se periodicky, ne při doručení:
// doručení kousku textu tak nečeká na API a nejdéle za `recheckMs` stream přestane.
import type { WebSocket } from 'ws';
import type { Identify } from './identify.ts';

export interface WatchOptions {
  /** Interval pingu; spojení bez pongu do dalšího úderu se ukončí. */
  heartbeatMs?: number | undefined;
  /** Interval opakovaného ověření u API. */
  recheckMs?: number | undefined;
}

interface Watched {
  authorization: string;
  company: string;
  user: string;
  alive: boolean;
}

/** Kód zavření, když ověření u API už neprojde (porušení pravidel přístupu). */
export const CLOSE_UNAUTHORIZED = 1008;

export class Watcher {
  private readonly watched = new Map<WebSocket, Watched>();
  private readonly timers: NodeJS.Timeout[];

  constructor(private readonly identify: Identify, { heartbeatMs = 30_000, recheckMs = 60_000 }: WatchOptions = {}) {
    this.timers = [setInterval(() => this.beat(), heartbeatMs), setInterval(() => void this.recheck(), recheckMs)];
    for (const timer of this.timers) timer.unref();
  }

  /** Hlídá spojení ověřeného uživatele; vrátí funkci, která hlídání ukončí. */
  add(ws: WebSocket, authorization: string, company: string, user: string): () => void {
    const watched: Watched = { authorization, company, user, alive: true };
    this.watched.set(ws, watched);
    ws.on('pong', () => {
      watched.alive = true;
    });

    return () => this.watched.delete(ws);
  }

  stop(): void {
    for (const timer of this.timers) clearInterval(timer);
  }

  private beat(): void {
    for (const [ws, watched] of this.watched) {
      if (!watched.alive) {
        ws.terminate();
        continue;
      }
      watched.alive = false;
      ws.ping();
    }
  }

  private async recheck(): Promise<void> {
    await Promise.all([...this.watched].map(async ([ws, watched]) => {
      try {
        const identity = await this.identify(watched.authorization, watched.company);
        if ('refused' in identity || identity.user !== watched.user) ws.close(CLOSE_UNAUTHORIZED, 'Přístup skončil');
      } catch {
        // API je dočasně nedostupné: spojení zůstane, ověří se při dalším intervalu.
      }
    }));
  }
}
