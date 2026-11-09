// Hygiena spojení aplikací (#219, review S2): ping/pong drží `Heartbeat`. Opakované ověření: gateway se periodicky znovu zeptá API (`GET /me`) a spojení uživatele,
// který se odhlásil nebo už není členem firmy, zavře. Ověřuje se periodicky, ne při doručení:
// doručení kousku textu tak nečeká na API a nejdéle za `recheckMs` stream přestane.
import type { WebSocket } from 'ws';
import { CLOSE_UNAUTHORIZED } from '../connection/handshake.ts';
import { Heartbeat, HEARTBEAT_MS } from '../connection/heartbeat.ts';
import { log } from '../logging/logger.ts';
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
}

export class Watcher {
  private readonly watched = new Map<WebSocket, Watched>();
  private readonly heartbeat: Heartbeat;
  private readonly recheckTimer: NodeJS.Timeout;

  constructor(private readonly identify: Identify, { heartbeatMs = HEARTBEAT_MS, recheckMs = 60_000 }: WatchOptions = {}) {
    this.heartbeat = new Heartbeat(heartbeatMs);
    this.recheckTimer = setInterval(() => void this.recheck(), recheckMs);
    this.recheckTimer.unref();
  }

  /** Hlídá spojení ověřeného uživatele; vrátí funkci, která hlídání ukončí. */
  add(ws: WebSocket, authorization: string, company: string, user: string): () => void {
    this.watched.set(ws, { authorization, company, user });
    const forget = this.heartbeat.add(ws);

    return () => {
      forget();
      this.watched.delete(ws);
    };
  }

  stop(): void {
    this.heartbeat.stop();
    clearInterval(this.recheckTimer);
  }

  private async recheck(): Promise<void> {
    await Promise.all([...this.watched].map(async ([ws, watched]) => {
      try {
        const identity = await this.identify(watched.authorization, watched.company);
        if ('refused' in identity || identity.user !== watched.user) ws.close(CLOSE_UNAUTHORIZED, 'Přístup skončil');
      } catch (error) {
        // API je dočasně nedostupné: spojení zůstane, ověří se při dalším intervalu.
        log.warn('identify_recheck_failed', { error });
      }
    }));
  }
}
