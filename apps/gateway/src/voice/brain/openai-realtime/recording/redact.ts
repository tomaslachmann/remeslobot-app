import { isIP } from 'node:net';

/**
 * Jediná pole, jejichž hodnota smí do nahrávky, v jakékoli hloubce události. Nahrávka půjde do veřejného
 * repa a artifact běhu je veřejný už sám, neznámé pole se proto zapíše jen jako `[odstraněno]`. Patří
 * sem i `session_id`, `expires_at`, `client_secret` nebo `rate_limits`.
 */
export const allowedFields: ReadonlySet<string> = new Set([
  // Obálka události a id, podle kterých se události párují.
  'type', 'event_id', 'previous_item_id', 'item_id', 'response_id', 'call_id', 'id', 'object',
  'content_index', 'output_index', 'audio_start_ms', 'audio_end_ms',
  // Odpovědi a položky historie.
  'session', 'conversation', 'response', 'item', 'part', 'status', 'status_details', 'reason', 'role',
  'content', 'text', 'transcript', 'delta', 'audio', 'name', 'arguments', 'input', 'output',
  'error', 'code', 'message', 'param',
  // Konfigurace relace a odpovědi.
  'model', 'output_modalities', 'instructions', 'tools', 'tool_choice', 'parallel_tool_calls', 'max_output_tokens',
  'reasoning', 'effort', 'tracing', 'truncation', 'format', 'rate', 'voice', 'speed', 'noise_reduction',
  'transcription', 'language', 'turn_detection', 'threshold', 'prefix_padding_ms', 'silence_duration_ms',
  'idle_timeout_ms', 'create_response', 'interrupt_response',
  // Schémata nástrojů ze scénáře.
  'description', 'parameters', 'properties', 'required', 'additionalProperties', 'enum', 'day', 'part_of_day', 'job',
  // Spotřeba.
  'usage', 'seconds', 'total_tokens', 'input_tokens', 'output_tokens', 'input_token_details', 'output_token_details',
  'cached_tokens', 'cached_tokens_details', 'text_tokens', 'audio_tokens', 'image_tokens',
]);

/** Objekty, u kterých se maže i vlastní `id`. */
const anonymousObjects: ReadonlySet<string> = new Set(['session', 'conversation']);

/** `delta` nese text jen u těchto událostí, u každé jiné ji bereme jako zvuk. */
const textDeltas: ReadonlySet<unknown> = new Set([
  'response.output_text.delta', 'response.output_audio_transcript.delta', 'response.function_call_arguments.delta',
  'conversation.item.input_audio_transcription.delta',
]);

/** Údaje uvnitř povoleného textu, třeba v chybové zprávě: klíče a id účtu, relace nebo požadavku podle předpony. */
// Hranice slova přes `\p{L}\p{M}`: `\b` a `\w` nezná česká písmena a zkomolily by třeba `zítřek-pozítří`.
const credentials = /(?<![\p{L}\p{M}\w])[se]k[-_][\w*.-]*\w/giu;
/** Za `user-` musí být číslice nebo velké písmeno, jinak by zmizela i běžná slova (`user-friendly`). */
const identifiers = /\b(?:(?:org|proj|sess|conv|req|grp)[-_]|user[-_](?=[\w-]*[\dA-Z]))[\w-]*\w/g;
const ipv4 = /\b\d{1,3}(?:\.\d{1,3}){3}\b/g;
const ipv6 = /[0-9a-f:]*:[0-9a-f:]*:[0-9a-f:.]*[0-9a-f:]/gi;

const removed = '[odstraněno]';

function withoutIpv6(match: string): string {
  // Dvojtečka před adresou nebo za ní patří k větě (`addr:2001:db8::1`).
  const address = match.replace(/^:(?!:)|(?<!:):$/g, '');
  return isIP(address) ? match.replace(address, removed) : match;
}

/** Událost jen s povolenými poli; zvuk v base64 nahradí jeho délka. */
export function redact(event: Record<string, unknown>, apiKey: string): Record<string, unknown> {
  const key = new RegExp(apiKey.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');

  function text(value: string): string {
    return value.replace(key, removed).replace(credentials, removed).replace(identifiers, removed)
      .replace(ipv4, removed).replace(ipv6, withoutIpv6);
  }
  function object(source: Record<string, unknown>, anonymous: boolean): Record<string, unknown> {
    return Object.fromEntries(Object.entries(source).map(([field, value]) => {
      if (!allowedFields.has(field) || (anonymous && field === 'id')) return [text(field), removed];
      const isAudio = field === 'audio' || (field === 'delta' && !textDeltas.has(source.type));
      if (isAudio && typeof value === 'string') return [field, { audio_bytes: Buffer.byteLength(value, 'base64') }];
      return [field, clean(value, anonymousObjects.has(field))];
    }));
  }
  function clean(value: unknown, anonymous: boolean): unknown {
    if (typeof value === 'string') return text(value);
    if (Array.isArray(value)) return value.map((entry) => clean(entry, false));
    if (typeof value === 'object' && value !== null) return object(value as Record<string, unknown>, anonymous);
    return value;
  }

  return object(event, false);
}

/** Poslední pojistka nad hotovým řádkem nahrávky, schválně širší než čištění: zbylo v něm něco podobného klíči? */
export function looksLikeKey(line: string, apiKey: string): boolean {
  return line.toLowerCase().includes(apiKey.toLowerCase()) || /(?<![\p{L}\p{M}])[se]k[-_]/iu.test(line);
}
