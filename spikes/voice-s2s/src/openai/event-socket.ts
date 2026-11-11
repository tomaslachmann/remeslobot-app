// WebSocket k OpenAI (GPT-Live i Realtime): JSON události v obou směrech, klíč v hlavičce Authorization.
// Zvuk jde base64 uvnitř JSON zpráv. Události do deníku zapisuje volající modul, tady jen doprava.
import WebSocket from 'ws';
import { openAiKey } from './key.ts';

export type ServerEvent = { type: string; [key: string]: any };

export type EventSocketHandlers = {
  open(): void;
  event(event: ServerEvent, at: number): void;
  closed(code: number, reason: string): void;
  failed(reason: string): void;
};

export class EventSocket {
  readonly #socket: WebSocket;
  #counter = 0;

  constructor(url: string, handlers: EventSocketHandlers) {
    this.#socket = new WebSocket(url, { headers: { Authorization: `Bearer ${openAiKey()}` } });
    this.#socket.on('open', () => handlers.open());
    this.#socket.on('message', (data) => {
      const at = Date.now();
      try {
        handlers.event(JSON.parse(data.toString()) as ServerEvent, at);
      } catch (error) {
        handlers.failed(`zpracování události: ${(error as Error).message}`);
      }
    });
    this.#socket.on('close', (code, reason) => handlers.closed(code, reason.toString().slice(0, 200)));
    this.#socket.on('error', (error) => handlers.failed(error.message));
    this.#socket.on('unexpected-response', (_request, response) => {
      let body = '';
      response.on('data', (chunk: Buffer) => (body += chunk.toString()));
      response.on('end', () => handlers.failed(`HTTP ${response.statusCode}: ${body.slice(0, 300)}`));
    });
  }

  get open(): boolean {
    return this.#socket.readyState === WebSocket.OPEN;
  }

  /** Pošle klientskou událost; vrátí její event_id (pro párování s potvrzením nebo chybou). */
  send(event: { type: string; [key: string]: unknown }): string {
    const eventId = typeof event.event_id === 'string' ? event.event_id : `evt_${Date.now()}_${++this.#counter}`;
    if (this.open) this.#socket.send(JSON.stringify({ ...event, event_id: eventId }));
    return eventId;
  }

  close(): void {
    if (this.#socket.readyState === WebSocket.OPEN || this.#socket.readyState === WebSocket.CONNECTING) this.#socket.close(1000);
  }
}
