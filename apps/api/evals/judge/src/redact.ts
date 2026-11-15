import type { JudgeProvider } from './providers/JudgeProvider.ts';
import { record } from './record.ts';

/**
 * Text chyby poskytovatele jde do shrnutí, logu i artefaktu, klíč v něm být nesmí. `sk-…` (i `sk-ant-…`) je
 * strukturovaný identifikátor, ne přirozený jazyk. Chyba autentizace má pevnou hlášku a její
 * původní text se nikam nedostane.
 */

const API_KEY = /\bsk-[A-Za-z0-9_-]+/g;

const AUTH_STATUSES: readonly unknown[] = [401, 403];

export const authFailed = (provider: JudgeProvider) => `${provider.label} odmítl přihlášení, zkontrolujte secret ${provider.keyVariable}`;

export function redact(text: string): string {
  return text.replace(API_KEY, 'sk-***');
}

/** Bezpečný text chyby z odpovědi poskytovatele; stav HTTP nese `metadata.http.status`. */
export function providerError(error: string, metadata: unknown, provider: JudgeProvider): string {
  return AUTH_STATUSES.includes(record(record(metadata).http).status) ? authFailed(provider) : redact(error);
}
