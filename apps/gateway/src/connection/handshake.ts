// Společná hygiena při navázání spojení pro všechny kanály gateway.
import type { Duplex } from 'node:stream';
import { log } from '../logging/logger.ts';

/** Klient do streamu nic neposílá; větší zprávu gateway odmítne (zavře spojení s 1009). */
export const MAX_PAYLOAD_BYTES = 1024;

/** Kód zavření, když spojení porušuje pravidla přístupu; klient ho nemá zkoušet znovu. */
export const CLOSE_UNAUTHORIZED = 1008;

/**
 * Klient může spojení shodit kdykoli během ověření (ECONNRESET); bez posluchače by chyba
 * socketu shodila celou gateway. Po předání do `ws` hlídá chyby on.
 */
export function ignoreSocketError(): void {}

/**
 * Socket po upgradu sám nečte, takže odchod klienta během čekání na API neuvidí; tady se
 * dozví konec spojení a zavře socket. Vrátí funkci, která hlídání ukončí (před předáním do `ws`).
 */
export function noticeDeparture(socket: Duplex): () => void {
  const leave = () => socket.destroy();
  socket.on('end', leave);
  socket.resume();

  return () => socket.off('end', leave);
}

const REASONS = { 401: 'Unauthorized', 403: 'Forbidden', 404: 'Not Found', 503: 'Service Unavailable' } as const;

/** `prefix` je kanál, který spojení odmítá; adresa bez kanálu ho nemá. */
export function refuse(socket: Duplex, status: keyof typeof REASONS, prefix?: string): void {
  if (!socket.writable) {
    socket.destroy();
    return;
  }
  log.warn('connection_refused', { status, prefix });
  // Klient, který spojení nezavře, tu socket jinak drží; odpověď stačí odeslat.
  socket.once('finish', () => socket.destroy());
  socket.end(`HTTP/1.1 ${status} ${REASONS[status]}\r\nConnection: close\r\n\r\n`);
}
