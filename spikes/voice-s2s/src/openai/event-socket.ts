// WebSocket k OpenAI (GPT-Live i Realtime): JSON události v obou směrech, klíč v hlavičce Authorization.
// Zvuk jde base64 uvnitř JSON zpráv. Události do deníku zapisuje volající modul; tady doprava a
// lokální log provozu (traffic-log.ts) všech zpráv v obou směrech, bez hlaviček.
import WebSocket from 'ws';
import { HttpsProxyAgent } from 'https-proxy-agent';
import { openAiKey } from './key.ts';
import { logEvent, logHttp, type TrafficTag } from './traffic/traffic-log.ts';

export type ServerEvent = { type: string; [key: string]: any };

export type EventSocketHandlers = {
  open(): void;
  event(event: ServerEvent, at: number): void;
  closed(code: number, reason: string): void;
  failed(reason: string): void;
};

export class EventSocket {
  readonly #socket: WebSocket;
  readonly #tag: TrafficTag;
  #counter = 0;

  constructor(url: string, tag: TrafficTag, handlers: EventSocketHandlers) {
    this.#tag = tag;
    logHttp(tag, 'out', { method: 'GET', url });
    const proxy = process.env.HTTPS_PROXY ?? process.env.https_proxy;
    this.#socket = new WebSocket(url, { ...(proxy ? { agent: new HttpsProxyAgent(proxy) } : {}), headers: { Authorization: `Bearer ${openAiKey()}` } });
    this.#socket.on('upgrade', (response) => logHttp(tag, 'in', { url, status: response.statusCode }));
    this.#socket.on('open', () => handlers.open());
    this.#socket.on('message', (data) => {
      const at = Date.now();
      try {
        const event = JSON.parse(data.toString()) as ServerEvent;
        logEvent(tag, 'in', event);
        handlers.event(event, at);
      } catch (error) {
        handlers.failed(`zpracování události: ${(error as Error).message}`);
      }
    });
    this.#socket.on('close', (code, reason) => handlers.closed(code, reason.toString().slice(0, 200)));
    this.#socket.on('error', (error) => handlers.failed(error.message));
    this.#socket.on('unexpected-response', (_request, response) => {
      let body = '';
      response.on('data', (chunk: Buffer) => (body += chunk.toString()));
      response.on('end', () => {
        logHttp(tag, 'in', { url, status: response.statusCode, body });
        handlers.failed(`HTTP ${response.statusCode}: ${body.slice(0, 300)}`);
      });
    });
  }

  get open(): boolean {
    return this.#socket.readyState === WebSocket.OPEN;
  }

  /** Pošle klientskou událost; vrátí její event_id (pro párování s potvrzením nebo chybou). */
  send(event: { type: string; [key: string]: unknown }): string {
    const eventId = typeof event.event_id === 'string' ? event.event_id : `evt_${Date.now()}_${++this.#counter}`;
    const body = { ...event, event_id: eventId };
    if (this.open) {
      logEvent(this.#tag, 'out', body);
      this.#socket.send(JSON.stringify(body));
    }
    return eventId;
  }

  close(): void {
    if (this.#socket.readyState === WebSocket.OPEN || this.#socket.readyState === WebSocket.CONNECTING) this.#socket.close(1000);
  }
}
