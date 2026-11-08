// Kanál WebSocketu gateway: varianta za jedním rozhraním. Nový kanál (třeba diktát) je nový
// modul a záznam v registru v `server.ts`, server se podle druhu nevětví.
import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';

export interface SocketChannel {
  /** Začátek adresy, kterou kanál obsluhuje. */
  prefix: string;
  upgrade(req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void>;
  close(): void;
}
