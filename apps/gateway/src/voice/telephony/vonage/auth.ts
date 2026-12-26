import { createHash, createHmac, timingSafeEqual } from 'node:crypto';

export type WebhookKeys = { apiKey: string; signatureSecret: string };

/** Stejné okno a kontrola syrového těla jako VonageWebhookSignature v API (#1033). */
export function verified(header: string | undefined, body: Buffer, keys: WebhookKeys): boolean {
  const match = /^Bearer ([\w-]+)\.([\w-]+)\.([\w-]+)$/i.exec(header ?? '');
  if (!match || !keys.signatureSecret || !keys.apiKey) return false;
  const expected = createHmac('sha256', keys.signatureSecret).update(match[1] + '.' + match[2]).digest();
  const actual = Buffer.from(match[3]!, 'base64url');
  if (actual.length !== expected.length || !timingSafeEqual(expected, actual)) return false;
  try {
    const meta = JSON.parse(Buffer.from(match[1]!, 'base64url').toString('utf8'));
    const claims = JSON.parse(Buffer.from(match[2]!, 'base64url').toString('utf8'));
    const now = Math.floor(Date.now() / 1000);
    const issued = Number(claims.iat);
    return meta.alg === 'HS256' && !meta.crit && claims.iss === 'Vonage' && claims.api_key === keys.apiKey
      && Number.isInteger(issued) && issued >= now - 300 && issued <= now + 30
      && (claims.exp === undefined || claims.exp > now) && (claims.nbf === undefined || claims.nbf <= now)
      && claims.payload_hash === createHash('sha256').update(body).digest('hex');
  } catch {
    return false;
  }
}
