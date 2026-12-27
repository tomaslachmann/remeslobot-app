import { isIP } from 'node:net';

/**
 * Pole, která se do nahrávky nedostanou, v jakékoli hloubce události. Nahrávka půjde do veřejného repa
 * a artifact běhu je veřejný už sám.
 */
export const removedFields: ReadonlySet<string> = new Set([
  // Přihlášení a hlavičky.
  'client_secret', 'api_key', 'authorization', 'headers', 'token',
  // Čí účet to je.
  'organization', 'organization_id', 'org_id', 'project', 'project_id', 'user', 'user_id', 'safety_identifier',
  // Relace u poskytovatele.
  'session_id', 'conversation_id', 'request_id', 'expires_at',
  // Síť.
  'ip', 'ip_address', 'client_ip',
  // Limity účtu (`rate_limits.updated`).
  'rate_limits',
]);

/** Objekty, u kterých se maže i vlastní `id`; id odpovědí, položek a volání zůstávají, páruje se podle nich. */
const anonymousObjects: ReadonlySet<string> = new Set(['session', 'conversation']);

/** Tytéž údaje uvnitř textu, třeba v chybové zprávě: klíče a id účtu, relace nebo požadavku podle předpony. */
const identifiers = /\b(?:sk|ek|org|proj|user|sess|conv|req)[-_][\w*.-]*\w/g;
const ipv4 = /\b\d{1,3}(?:\.\d{1,3}){3}\b/g;
const ipv6 = /[0-9a-f:]*:[0-9a-f:]*:[0-9a-f:.]*[0-9a-f:]/gi;

const removed = '[odstraněno]';

/** Událost bez citlivých údajů; zvuk v base64 nahradí jen jeho délka. */
export function redact(event: Record<string, unknown>, apiKey: string): Record<string, unknown> {
  function text(value: string): string {
    return value.replaceAll(apiKey, removed).replace(identifiers, removed).replace(ipv4, removed)
      .replace(ipv6, (match) => isIP(match) ? removed : match);
  }
  function object(source: Record<string, unknown>, anonymous: boolean): Record<string, unknown> {
    const isAudioDelta = source.type === 'response.output_audio.delta';
    return Object.fromEntries(Object.entries(source)
      .filter(([key]) => !removedFields.has(key.toLowerCase()) && !(anonymous && key === 'id'))
      .map(([key, value]) => typeof value === 'string' && (key === 'audio' || (isAudioDelta && key === 'delta'))
        ? [key, { audio_bytes: Buffer.byteLength(value, 'base64') }]
        : [key, clean(value, anonymousObjects.has(key))]));
  }
  function clean(value: unknown, anonymous: boolean): unknown {
    if (typeof value === 'string') return text(value);
    if (Array.isArray(value)) return value.map((entry) => clean(entry, false));
    if (typeof value === 'object' && value !== null) return object(value as Record<string, unknown>, anonymous);
    return value;
  }

  return object(event, false);
}
