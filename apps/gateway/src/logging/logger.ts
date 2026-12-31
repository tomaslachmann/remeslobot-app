// Provozní log gateway (#757): jeden JSON na řádek na stdout, bez závislostí. Tvar záznamu je
// uzavřený (úroveň, událost, kód, prefix cesty, port, lokální ID deníku hovoru, ID hovoru z kontraktu telefonu, volající jen jako značka, druh chyby,
// délka a spotřeba řeči, výsledek a útrata odpovědi mozku), aby se do logu nedostal token,
// cookie, ID relace, tělo ani text zprávy. Proto z chyby jde jen její druh, nikdy `message`:
// v textu chyby může být cokoli z toho.
import type { PhoneError } from '@remeslobot/contracts';

type Level = 'info' | 'warn' | 'error';

export type LogEvent =
  | 'gateway_listening'
  | 'relay_listening'
  | 'connection_refused'
  | 'upgrade_failed'
  | 'relay_failed'
  | 'identify_failed'
  | 'identify_recheck_failed'
  | 'storefront_api_failed'
  | 'storefront_poll_refused'
  | 'call_status'
  | 'call_recording_failed'
  | 'call_recording_cleanup_failed'
  | 'call_region_refused'
  | 'phone_webhook_rejected'
  | 'call_started'
  | 'call_transcript_redacted'
  | 'call_ended'
  | 'call_media_failed'
  | 'call_media_stalled'
  | 'phone_request_failed'
  | 'brain_responded'
  | 'brain_failed'
  | 'voice_listening'
  | 'tts_anomaly'
  | 'speech_synthesized'
  | 'speech_spend_failed'
  | 'speech_api_failed'
  | 'speech_token_failed'
  | 'speech_failed';

/** Proč neprošel podpis webhooku telefonie (#250); kódy sdílené s API mají stejné názvy. */
export type WebhookRejection =
  | 'not_configured' | 'missing_token' | 'malformed_token' | 'bad_signature' | 'wrong_account' | 'wrong_application'
  | 'missing_iat' | 'stale_iat' | 'future_iat' | 'outside_validity' | 'payload_hash_mismatch';

/** Požadavek `voice` na `/internal/phone/*` (#253) a proč neuspěl. */
export type PhoneRequest = 'open_call' | 'call_tool' | 'utterance' | 'reply' | 'end_call';
export type PhoneFailure = 'unavailable' | 'rejected' | 'invalid_response';

export interface LogFields {
  /** Stav HTTP, nebo kód zavření WebSocketu, když se spojení odmítá až po handshaku. */
  status?: number | undefined;
  /** Konstanta kanálu, nikdy adresa požadavku: v té je ID firmy, slug a kurzor. */
  prefix?: string | undefined;
  port?: number;
  /** Lokální ID deníku, ne identifikátor od operátora. Číslo volajícího se nikdy nezapisuje. */
  journalId?: string;
  phase?: 'started' | 'ringing' | 'answered' | 'media_closed' | 'completed' | 'failed';
  reason?: WebhookRejection;
  caller?: '***' | 'withheld';
  /** ID hovoru z kontraktu telefonu (`phone/common.json`): do logu smí, číslo volajícího nenese. */
  callId?: string | undefined;
  request?: PhoneRequest;
  failure?: PhoneFailure;
  code?: PhoneError['code'] | undefined;
  /** Zachycená chyba; do logu jde jen její druh. */
  error?: unknown;
  /** Kolik vteřin řeči vzniklo (#2446) a jestli doběhla celá. */
  seconds?: number;
  complete?: boolean;
  /** Úsek hovoru (#1011): pořadí v odpovědi, model hlasu a jestli ho zastavilo přerušení, ne chyba. */
  segmentId?: number;
  model?: string;
  cancelled?: boolean;
  /** Tokeny, které za řeč nebo odpověď mozku ohlásil poskytovatel; bez nich je neznáme. */
  inputTokens?: number | undefined;
  outputTokens?: number | undefined;
  /** Jak skončila odpověď mozku (#251) a její cena v miliontinách dolaru. */
  outcome?: 'completed' | 'cancelled' | 'incomplete' | 'failed';
  costMicrousd?: number | undefined;
}

/** Jména vestavěných chyb; `name` jde nastavit na cokoli, proto seznam a ne přímé převzetí. */
const KNOWN_ERRORS: ReadonlySet<string> = new Set(['Error', 'TypeError', 'RangeError', 'SyntaxError', 'URIError', 'TimeoutError', 'AbortError']);

function errorKind(error: unknown): string {
  return error instanceof Error && KNOWN_ERRORS.has(error.name) ? error.name : 'unknown';
}

// Pole se vypisují jednotlivě: rozbalení objektu by propustilo i to, co typ nezná.
// `console.log` a ne `process.stdout.write`: chyba zápisu (EPIPE) tak gateway neshodí.
function write(level: Level, event: LogEvent, fields: LogFields): void {
  const { status, prefix, port, journalId, phase, reason, caller, callId, request, failure, code, error, seconds, complete, segmentId, model, cancelled, inputTokens, outputTokens, outcome, costMicrousd } = fields;
  console.log(JSON.stringify({ level, event, status, prefix, port, journalId, phase, reason, caller, callId, request, failure, code, error: 'error' in fields ? errorKind(error) : undefined, seconds, complete, segmentId, model, cancelled, inputTokens, outputTokens, outcome, costMicrousd }));
}

export const log = {
  info: (event: LogEvent, fields: LogFields = {}) => write('info', event, fields),
  warn: (event: LogEvent, fields: LogFields = {}) => write('warn', event, fields),
  error: (event: LogEvent, fields: LogFields = {}) => write('error', event, fields),
};
