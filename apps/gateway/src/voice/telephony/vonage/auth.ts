import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import type { WebhookRejection } from '../../../logging/logger.ts';

export type WebhookKeys = { apiKey: string; signatureSecret: string; applicationId: string };

const decode = (part: string) => JSON.parse(Buffer.from(part, 'base64url').toString('utf8'));

/**
 * Důvod odmítnutí, nebo `null`, když podpis platí. Stejné okno, kontrola syrového těla a kódy
 * jako VonageWebhookSignature v API (#1033). Kód jde jen do logu, ven je vždy obecné 401.
 */
export function rejection(header: string | undefined, body: Buffer, keys: WebhookKeys): WebhookRejection | null {
  if (!keys.signatureSecret || !keys.apiKey) return 'not_configured';
  if (!header) return 'missing_token';
  const match = /^Bearer ([\w-]+)\.([\w-]+)\.([\w-]+)$/i.exec(header);
  if (!match) return 'malformed_token';
  const expected = createHmac('sha256', keys.signatureSecret).update(match[1] + '.' + match[2]).digest();
  const actual = Buffer.from(match[3]!, 'base64url');
  if (actual.length !== expected.length || !timingSafeEqual(expected, actual)) return 'bad_signature';
  try {
    const meta = decode(match[1]!);
    const claims = decode(match[2]!);
    const now = Math.floor(Date.now() / 1000);
    if (meta.alg !== 'HS256' || meta.crit) return 'malformed_token';
    if (claims.iss !== 'Vonage' || claims.api_key !== keys.apiKey) return 'wrong_account';
    if (claims.application_id !== keys.applicationId) return 'wrong_application';
    const issued = Number(claims.iat);
    if (!Number.isInteger(issued)) return 'missing_iat';
    if (issued < now - 300) return 'stale_iat';
    if (issued > now + 30) return 'future_iat';
    if ((claims.exp !== undefined && !(claims.exp > now)) || (claims.nbf !== undefined && !(claims.nbf <= now))) return 'outside_validity';
    return claims.payload_hash === createHash('sha256').update(body).digest('hex') ? null : 'payload_hash_mismatch';
  } catch {
    return 'malformed_token';
  }
}
