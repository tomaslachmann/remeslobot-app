// Přehrání textu do hovoru přes Voice API: PUT /v1/calls/{uuid}/talk s JWT aplikace, DELETE ho zastaví.
import { settings } from '../config/settings.ts';
import { applicationJwt } from './jwt.ts';

export type TalkResponse = { http: number; message: string | null };

export async function putTalk(callUuid: string, text: string): Promise<TalkResponse> {
  const response = await fetch(`${settings.vonageApi}/v1/calls/${encodeURIComponent(callUuid)}/talk`, {
    method: 'PUT',
    headers: { authorization: `Bearer ${applicationJwt()}`, 'content-type': 'application/json', accept: 'application/json' },
    body: JSON.stringify({ text, language: 'cs-CZ' }),
  });
  const body = (await response.json().catch(() => ({}))) as { message?: string; title?: string };
  return { http: response.status, message: body.message ?? body.title ?? null };
}

export async function deleteTalk(callUuid: string): Promise<TalkResponse> {
  const response = await fetch(`${settings.vonageApi}/v1/calls/${encodeURIComponent(callUuid)}/talk`, {
    method: 'DELETE',
    headers: { authorization: `Bearer ${applicationJwt()}`, accept: 'application/json' },
  });
  const body = (await response.json().catch(() => ({}))) as { message?: string; title?: string };
  return { http: response.status, message: body.message ?? body.title ?? null };
}
