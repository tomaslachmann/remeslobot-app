// JWT aplikace Vonage (RS256, application_id) pro Voice API. Klíč se čte za běhu a nikam se nevypisuje.
import { createSign, randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { expandHome, secret } from '../config/env.ts';

const base64url = (input: string) => Buffer.from(input).toString('base64url');
let privateKey: string | null = null;

export function applicationJwt(ttlSeconds = 300): string {
  privateKey ??= readFileSync(expandHome(secret('VONAGE_PRIVATE_KEY_PATH')), 'utf8');
  const now = Math.floor(Date.now() / 1000);
  const header = base64url(JSON.stringify({ alg: 'RS256', typ: 'JWT' }));
  const claims = base64url(
    JSON.stringify({ application_id: secret('VONAGE_APPLICATION_ID'), iat: now, exp: now + ttlSeconds, jti: randomUUID() }),
  );
  const signer = createSign('RSA-SHA256');
  signer.update(`${header}.${claims}`);
  return `${header}.${claims}.${signer.sign(privateKey).toString('base64url')}`;
}
