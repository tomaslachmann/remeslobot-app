import { expect, it } from 'vitest';
import { requestKey } from '../../api/idempotency/RequestKey';
import { SERVER_FAILURE_MESSAGE } from '../../api/rejection';
import { fakeServer } from '../../testSupport/fakeServer';
import { requestPhoneCode } from './requestPhoneCode';

const send = (reply: { status: number; body?: unknown }) => requestPhoneCode(fakeServer(() => reply).api, '603 118 427', requestKey(() => 'tap-1'));

it.each([6, 4])('odeslaný kód vrátí, za kolik sekund jde poslat znovu a kolik má číslic (%i)', async (codeLength) => {
  expect(await send({ status: 202, body: { code_length: codeLength, expires_in: 600, resend_after: 60 } })).toEqual({
    status: 'sent',
    resendAfter: 60,
    codeLength,
  });
});

it.each([
  ['neplatný tvar čísla', { message: 'Neplatné telefonní číslo.', code: 'invalid_phone', retry_after: null }],
  ['číslo, na které kód nepošleme', { message: 'Na toto číslo kód neposíláme; zadej mobilní číslo.', code: 'unsupported_phone' }],
  ['neplatný vstup pole phone', { message: 'Pole telefon je příliš dlouhé.', errors: { phone: ['Pole telefon je příliš dlouhé.'] } }],
])('422 (%s) je chyba čísla, patří pod pole', async (_name, body) => {
  expect(await send({ status: 422, body })).toEqual({
    status: 'invalidPhone',
    rejection: expect.objectContaining({ message: body.message }),
  });
});

it.each([
  ['429 moc pokusů', { status: 429, body: { message: 'Příliš mnoho požadavků, zkus to později.', code: 'rate_limited', retry_after: 30 } }],
  ['409', { status: 409, body: { message: 'Tento identifikátor už patří jinému uživateli.', code: 'identity_taken' } }],
  ['porucha serveru', { status: 500 }],
])('%s se čísla netýká, zůstane chybou obrazovky', async (_name, reply) => {
  const outcome = await send(reply);

  expect(outcome.status).toBe('rejected');
  if (reply.status === 500) expect(outcome).toMatchObject({ rejection: { message: SERVER_FAILURE_MESSAGE } });
});
