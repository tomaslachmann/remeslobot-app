import { verify } from 'node:crypto';
import { expect, it, vi } from 'vitest';
import { answer, applicationKey, operator, options } from './testing/operator.ts';

function rest() {
  const send = vi.fn(async (_url: string, _init: RequestInit) => new Response(null, { status: 204 }));
  vi.stubGlobal('fetch', send);
  return send;
}

it('přepojí a zavěsí podepsaným požadavkem s krátkou platností a časovým limitem', async () => {
  const { connect } = await operator();
  const { call, ended } = await connect();
  const send = rest();
  const limit = new AbortController().signal;
  const timeout = vi.spyOn(AbortSignal, 'timeout').mockReturnValue(limit);
  await call.transfer('+420777555666');
  await call.hangup();
  expect(send.mock.calls.map(([, request]) => JSON.parse(String(request.body)))).toEqual([
    { action: 'transfer', destination: { type: 'ncco', ncco: [
      { action: 'connect', from: answer.to, endpoint: [{ type: 'phone', number: '420777555666' }] },
    ] } },
    { action: 'hangup' },
  ]);
  expect(timeout.mock.calls).toEqual([[5000], [5000]]);
  for (const [url, request] of send.mock.calls) {
    expect(url).toBe('https://api.nexmo.com/v1/calls/' + answer.uuid);
    expect(request).toMatchObject({ method: 'PUT', redirect: 'error' });
    expect(request.signal).toBe(limit);
    const [header, payload, signature] = new Headers(request.headers).get('authorization')!.slice(7).split('.');
    expect(verify('RSA-SHA256', Buffer.from(header + '.' + payload), applicationKey, Buffer.from(signature!, 'base64url'))).toBe(true);
    const claims = JSON.parse(Buffer.from(payload!, 'base64url').toString());
    expect(claims.application_id).toBe(options.applicationId);
    expect(claims.exp - claims.iat).toBe(60);
    expect(Math.abs(claims.iat - Date.now() / 1000)).toBeLessThan(10);
  }
  // Povel k zavěšení není konec, ten ohlásí až operátor.
  expect(ended).not.toHaveBeenCalled();
});

it.each([
  ['https://api-eu-3.vonage.com', 'https://api-eu-3.vonage.com'],
  ['https://api-us-4.vonage.com/', 'https://api-us-4.vonage.com'],
  ['https://api-ap.vonage.com', 'https://api-ap.vonage.com'],
])('hovor v regionu %s řídí tam', async (region_url, origin) => {
  const { connect, logs } = await operator();
  const { call } = await connect({ ...answer, region_url });
  const send = rest();
  await call.transfer('420777555666');
  await call.hangup();
  expect(send.mock.calls.map(([url]) => url)).toEqual(Array(2).fill(origin + '/v1/calls/' + answer.uuid));
  expect(JSON.stringify(logs())).not.toContain('call_region_refused');
});

it.each([
  'http://api-eu-3.vonage.com',
  'https://api-eu-3.vonage.com:8443',
  'https://api-eu-3.vonage.com.example.test',
  'https://example.test/api-eu-3.vonage.com',
  'https://api-eu-3.vonage.com@example.test',
  'https://xapi-eu-3.vonage.com',
  'https://api-eu-3xvonage.com',
  'https://169.254.169.254',
  'api-eu-3.vonage.com',
  42,
])('na cizí adresu %s klíč nepošle, použije výchozí a zapíše to', async (region_url) => {
  const { connect, logs } = await operator();
  const { call } = await connect({ ...answer, region_url });
  const send = rest();
  await call.hangup();
  expect(send.mock.calls.map(([url]) => url)).toEqual(['https://api.nexmo.com/v1/calls/' + answer.uuid]);
  expect(logs()).toContainEqual({ level: 'warn', event: 'call_region_refused' });
});

it('neplatné číslo i odmítnutí operátorem vrátí jako odmítnutý slib bez detailu', async () => {
  const { connect } = await operator();
  const { call } = await connect();
  const send = rest();
  await expect(call.transfer('112')).rejects.toThrow('Neplatné číslo');
  expect(send).not.toHaveBeenCalled();
  send.mockResolvedValueOnce(new Response('interní detail operátora', { status: 503 }));
  await expect(call.transfer('420777555666')).rejects.toThrow('Řízení hovoru selhalo (HTTP 503).');
});
