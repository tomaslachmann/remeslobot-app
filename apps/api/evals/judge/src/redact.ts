import { record } from './record.ts';

/**
 * Text chyby poskytovatele jde do shrnutí, logu i artefaktu, klíč v něm být nesmí. `sk-…` je
 * strukturovaný identifikátor, ne přirozený jazyk. Chyba autentizace má pevnou hlášku a její
 * původní text se nikam nedostane.
 */

const API_KEY = /\bsk-[A-Za-z0-9_-]+/g;

const AUTH_STATUSES: readonly unknown[] = [401, 403];

export const AUTH_FAILED = 'OpenAI odmítl přihlášení, zkontrolujte secret OPENAI_API_KEY';

export function redact(text: string): string {
  return text.replace(API_KEY, 'sk-***');
}

/** Bezpečný text chyby z odpovědi poskytovatele; stav HTTP nese `metadata.http.status`. */
export function providerError(error: string, metadata: unknown): string {
  return AUTH_STATUSES.includes(record(record(metadata).http).status) ? AUTH_FAILED : redact(error);
}
