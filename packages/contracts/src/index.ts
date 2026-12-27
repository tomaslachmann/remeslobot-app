// Klient API generovaný z OpenAPI (ADR 0035). Typy v `schema.ts` se negenerují ručně:
// spusť `pnpm contracts` a CI zkontroluje, že odpovídají API.
import createClient, { mergeHeaders, type ClientOptions } from 'openapi-fetch';
import type { components, paths } from './schema.ts';

export type { components, paths } from './schema.ts';
export type Unit = components['schemas']['Unit'];
export { unitCatalog } from './unit-catalog.ts';
export type { FailureCategory, ModelEvent, ModelEventType, StopReason } from './events.ts';
export type { ConversationStreamMessage, ConversationStreamMessageType, ConversationTextRetracted, ConversationTurnEvent } from './conversation.ts';
export type { StorefrontAuthor, StorefrontEvent } from './storefront.ts';
// Kontrakt služby `voice` a Laravelu (#1008): schémata jsou v `phone/`, typy hlídá `src/phone/phone.test.ts`.
export type { AnsweredCall, CallPhrases, CallVariant, DeclinedCall, OpenCallRequest, OpenCallResponse, SessionConfig, SessionTool } from './phone/openCall.ts';
export type { CallToolRequest, CallToolResponse } from './phone/callTool.ts';
export type { CallerUtterance, RecordedMessage, ReplySentence, SpokenReply } from './phone/transcript.ts';
export type { EndCallRequest, RoleSpend } from './phone/endCall.ts';
export type { PhoneError } from './phone/phoneError.ts';
export { TOOL_EXECUTORS } from './phone/openCall.ts';
export { TOOL_DECISIONS } from './phone/callTool.ts';
export { UNPROCESSABLE_CODES } from './phone/phoneError.ts';
export type { Middleware } from 'openapi-fetch';

/**
 * `options` předá klientovi např. vlastní `fetch` (testy).
 *
 * Každý požadavek nese `Accept: application/json` (#382): server pak odpoví JSON i tam, kde se
 * framework rozhoduje podle `expectsJson()`, např. údržba spuštěná s `--render` nebo `--redirect`
 * vrátí český text 503 místo HTML. Hlavička je tady, protože přes tuhle funkci jde každý klient
 * API (mobil i kdokoli další s kontraktem). Hlavičky z `options` i z jednotlivého požadavku se
 * přidají k ní a `Accept` smí přepsat; `Content-Type` u JSON i `FormData` dál řeší openapi-fetch.
 * Hlavičky klienta se tu slijí předem, takže `null` v `options.headers` hlavičku neodebere jako
 * v openapi-fetch; u jednotlivého požadavku `null` funguje dál.
 */
export function createApiClient(baseUrl: string, options: Omit<ClientOptions, 'baseUrl'> = {}) {
  return createClient<paths>({ ...options, baseUrl, headers: mergeHeaders({ Accept: 'application/json' }, options.headers) });
}

export type ApiClient = ReturnType<typeof createApiClient>;

export { heardSentence, plainRun, sameRuns, sentenceLines, type Emphasis, type SentenceLine, type TextRun } from './sentence/sentenceMarkup.ts';
export type { LineMark } from './sentence/lineKind.ts';
