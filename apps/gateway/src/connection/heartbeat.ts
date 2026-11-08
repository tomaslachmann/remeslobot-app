// Ping/pong pro všechny kanály: spojení, které na ping do dalšího úderu neodpoví, gateway ukončí
// (`terminate()`), aby se neposílalo do mrtvého spojení.
import type { WebSocket } from 'ws';

export const HEARTBEAT_MS = 30_000;

export class Heartbeat {
  private readonly alive = new Map<WebSocket, boolean>();
  private readonly timer: NodeJS.Timeout;

  constructor(intervalMs: number = HEARTBEAT_MS) {
    this.timer = setInterval(() => this.beat(), intervalMs);
    this.timer.unref();
  }

  /** Hlídá spojení; vrátí funkci, která hlídání ukončí. */
  add(ws: WebSocket): () => void {
    this.alive.set(ws, true);
    ws.on('pong', () => {
      if (this.alive.has(ws)) this.alive.set(ws, true);
    });

    return () => this.alive.delete(ws);
  }

  stop(): void {
    clearInterval(this.timer);
  }

  private beat(): void {
    for (const [ws, alive] of this.alive) {
      if (!alive) {
        ws.terminate();
        continue;
      }
      this.alive.set(ws, false);
      ws.ping();
    }
  }
}
