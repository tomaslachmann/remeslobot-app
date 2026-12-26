import type {
  CallerUtterance, CallToolRequest, CallToolResponse, EndCallRequest, OpenCallRequest, OpenCallResponse, PhoneError, RecordedMessage, SpokenReply,
} from '@remeslobot/contracts';
import { log, type LogFields, type PhoneFailure, type PhoneRequest } from '../../logging/logger.ts';
import { postWithRetries } from '../http/post.ts';
import { PHONE_LIMITS, type PhoneLimits } from './limits.ts';
import { callId, callToolResponse, noContent, openCallResponse, phoneError, recordedMessage, toolName } from './responses.ts';
import type { Shape } from './shape.ts';
import { signedHeaders } from './signature.ts';

/**
 * `unavailable`: chyba sítě, časový limit nebo 5xx i po opakování. `rejected`: Laravel požadavek odmítl
 * a stejný neprojde ani příště. `invalid_response`: odpověď mimo kontrakt.
 */
type Failed = { ok: false; failure: PhoneFailure; code?: PhoneError['code'] | undefined };
export type PhoneResult<T> = { ok: true; value: T } | Failed;

/**
 * Klient `/internal/phone/*` (#253, kontrakt `packages/contracts/phone`). Metody nevyhazují: selhání vrátí
 * a zapíšou do logu bez obsahu hovoru. Klíč idempotence (`call_id`, `tool_call_id`, `seq`) dodá volající.
 */
export function phoneBackend(apiUrl: string, secret: string, limits: PhoneLimits = PHONE_LIMITS, send = fetch) {
  if (secret.trim().length < 32) throw new Error('Tajemství podpisu telefonu musí mít alespoň 32 znaků.');
  // Vadná adresa selže tady, ne až v hovoru.
  const calls = new URL('/internal/phone/calls', apiUrl);

  function failed(request: PhoneRequest, failure: PhoneFailure, fields: Pick<LogFields, 'callId' | 'status' | 'code'>): Failed {
    log.error('phone_request_failed', { request, failure, ...fields });

    return { ok: false, failure, code: fields.code };
  }

  /** ID hovoru jde do cesty; mimo tvar kontraktu by vedlo na jiný endpoint. */
  async function post<T>(request: PhoneRequest, id: string, path: string, payload: object, shape: Shape<T>, success = 200): Promise<PhoneResult<T>> {
    if (!callId(id)) return failed(request, 'rejected', { code: 'invalid_request' });
    const url = new URL(calls.pathname + path, calls);
    const body = JSON.stringify(payload);
    const response = await postWithRetries(url, body, () => signedHeaders(secret, url.pathname, body), limits[request], readText, send);
    const status = response?.status;
    if (!response || response.status >= 500) return failed(request, 'unavailable', { callId: id, status });
    const answer = parse(response.text);
    if (response.status >= 400) return failed(request, 'rejected', { callId: id, status, code: phoneError(answer) ? answer.code : undefined });
    if (response.status !== success || !shape(answer)) return failed(request, 'invalid_response', { callId: id, status });

    return { ok: true, value: answer };
  }

  return {
    /** Číslo bez firmy (`unknown_number`) se nepřebírá stejně jako `answer: false`: není za koho mluvit. */
    async openCall(call: OpenCallRequest): Promise<PhoneResult<OpenCallResponse>> {
      const result = await post('open_call', call.call_id, '', call, openCallResponse);

      return !result.ok && result.code === 'unknown_number' ? { ok: true, value: { answer: false } } : result;
    },
    async callTool(id: string, name: string, call: CallToolRequest): Promise<PhoneResult<CallToolResponse>> {
      // Název vymýšlí model a taky jde do cesty.
      if (!toolName(name)) return failed('call_tool', 'rejected', { code: 'invalid_request' });

      return post('call_tool', id, `/${id}/tools/${name}`, call, callToolResponse);
    },
    recordUtterance: (id: string, utterance: CallerUtterance): Promise<PhoneResult<RecordedMessage>> =>
      post('utterance', id, `/${id}/utterances`, utterance, recordedMessage),
    recordReply: (id: string, reply: SpokenReply): Promise<PhoneResult<RecordedMessage>> =>
      post('reply', id, `/${id}/sentences`, reply, recordedMessage),
    endCall: (id: string, end: EndCallRequest): Promise<PhoneResult<undefined>> =>
      post('end_call', id, `/${id}/end`, end, noContent, 204),
  };
}

/** Odmítnutí platí i bez těla, opakovat se nesmí; u úspěchu je nepřečtené tělo chyba sítě. */
async function readText(response: Response): Promise<string> {
  try {
    return await response.text();
  } catch (error) {
    if (response.status >= 400) return '';
    throw error;
  }
}

function parse(body: string): unknown {
  try {
    return JSON.parse(body);
  } catch {
    return undefined;
  }
}
