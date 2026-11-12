// Přihlášení servisním účtem Google bez balíčků: JWT RS256 (node:crypto) vyměněný na token_uri za access token,
// držený v paměti a obnovený před vypršením. Soubor s klíčem se čte za běhu; private_key ani token se nevypisují.
import { createSign } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { expandHome, secret, type SecretName } from '../../../voice-latency/src/config/env.ts';

type Account = { client_email: string; private_key: string; token_uri: string; project_id: string };
let account: Account | null = null;
let cached: { token: string; expiresAt: number } | null = null;

const base64url = (input: string) => Buffer.from(input).toString('base64url');
const load = (): Account => (account ??= JSON.parse(readFileSync(expandHome(secret('GOOGLE_TTS_CREDENTIALS_PATH' as SecretName)), 'utf8')) as Account);

export const cloudProjectId = (): string => load().project_id;

export async function accessToken(): Promise<string> {
  if (cached !== null && cached.expiresAt - Date.now() > 60_000) return cached.token;
  const { client_email, private_key, token_uri } = load();
  const now = Math.floor(Date.now() / 1000);
  const unsigned = `${base64url(JSON.stringify({ alg: 'RS256', typ: 'JWT' }))}.${base64url(JSON.stringify({ iss: client_email, scope: 'https://www.googleapis.com/auth/cloud-platform', aud: token_uri, iat: now, exp: now + 3600 }))}`;
  const signature = createSign('RSA-SHA256').update(unsigned).sign(private_key).toString('base64url');
  const response = await fetch(token_uri, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer', assertion: `${unsigned}.${signature}` }) });
  const body = (await response.json()) as { access_token?: string; expires_in?: number; error?: string; error_description?: string };
  if (!response.ok || body.access_token === undefined) throw new Error(`Token HTTP ${response.status}: ${body.error ?? ''} ${body.error_description ?? ''}`);
  cached = { token: body.access_token, expiresAt: Date.now() + (body.expires_in ?? 3600) * 1000 };
  return cached.token;
}
