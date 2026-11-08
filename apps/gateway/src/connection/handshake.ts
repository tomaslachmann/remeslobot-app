// Společná hygiena při navázání spojení pro všechny kanály gateway.
import type { Duplex } from 'node:stream';

/** Klient do streamu nic neposílá; větší zprávu gateway odmítne (zavře spojení s 1009). */
export const MAX_PAYLOAD_BYTES = 1024;

/** Kód zavření, když spojení porušuje pravidla přístupu; klient ho nemá zkoušet znovu. */
export const CLOSE_UNAUTHORIZED = 1008;

/**
 * Klient může spojení shodit kdykoli během ověření (ECONNRESET); bez posluchače by chyba
 * socketu shodila celou gateway. Po předání do `ws` hlídá chyby on.
 */
export function ignoreSocketError(): void {}

const REASONS = { 401: 'Unauthorized', 403: 'Forbidden', 404: 'Not Found', 503: 'Service Unavailable' } as const;

export function refuse(socket: Duplex, status: keyof typeof REASONS): void {
  if (!socket.writable) {
    socket.destroy();
    return;
  }
  socket.end(`HTTP/1.1 ${status} ${REASONS[status]}\r\nConnection: close\r\n\r\n`);
}
