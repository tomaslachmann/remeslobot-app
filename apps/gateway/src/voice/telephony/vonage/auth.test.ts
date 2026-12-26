import { createHash } from 'node:crypto';
import { expect, it } from 'vitest';
import { answer, operator, signed } from './testing/operator.ts';

const body = JSON.stringify(answer);
const now = () => Math.floor(Date.now() / 1000);

it.each<[string, () => string]>([
  ['missing_token', () => ''],
  ['malformed_token', () => 'Bearer x'],
  ['bad_signature', () => 'Bearer x.y.z'],
  ['bad_signature', () => signed(body, { secret: 'jine-tajemstvi' })],
  ['malformed_token', () => signed(body, { header: { alg: 'none' } })],
  ['malformed_token', () => signed(body, { header: { crit: ['exp'] } })],
  ['wrong_account', () => signed(body, { claims: { iss: 'Jiný' } })],
  ['wrong_account', () => signed(body, { claims: { api_key: 'jiny-ucet' } })],
  ['wrong_application', () => signed(body, { claims: { application_id: 'jina-aplikace' } })],
  ['missing_iat', () => signed(body, { claims: { iat: undefined } })],
  ['stale_iat', () => signed(body, { claims: { iat: now() - 310 } })],
  ['future_iat', () => signed(body, { claims: { iat: now() + 60 } })],
  ['outside_validity', () => signed(body, { claims: { exp: now() - 1 } })],
  ['outside_validity', () => signed(body, { claims: { nbf: now() + 20 } })],
  ['payload_hash_mismatch', () => signed(JSON.stringify({ ...answer, to: '420777000000' }))],
])('odmítne webhook a zapíše jen důvod %s', async (reason, token) => {
  const { send, connected, logs } = await operator();
  const header = token();
  expect((await send('answer', body, header)).status).toBe(401);
  expect(connected).not.toHaveBeenCalled();
  expect(logs()).toEqual([{ level: 'warn', event: 'phone_webhook_rejected', reason }]);
});

it('hash platí pro syrové bajty, ne pro přeparsovaný JSON', async () => {
  const spaced = JSON.stringify(answer, null, 2);
  const { send } = await operator();
  const reparsed = createHash('sha256').update(body).digest('hex');
  expect((await send('answer', spaced, signed(spaced, { claims: { payload_hash: reparsed } }))).status).toBe(401);
  expect((await send('answer', spaced)).status).toBe(200);
});

it('platný exp a nbf projdou, bez tajemství neprojde nic', async () => {
  const { send } = await operator();
  expect((await send('answer', body, signed(body, { claims: { exp: now() + 60, nbf: now() - 1 } }))).status).toBe(200);
  const unset = await operator({ signatureSecret: '' });
  expect((await unset.send('answer', body, signed(body, { secret: '' }))).status).toBe(401);
});
