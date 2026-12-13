import { describe, expect, it } from 'vitest';
import { submitSignIn } from '@/signIn/submitSignIn';
import { signInDeps } from '@/testSupport/signInDeps';
import { requestKey } from './idempotency/RequestKey';
import { byCode, isCode, rejectionOf, SERVER_FAILURE_MESSAGE } from './rejection';

const signIn = (reply: Parameters<typeof signInDeps>[0]) => {
  const { deps } = signInDeps(reply);

  return submitSignIn(deps, 'phone', { phone: '603118427', code: '1' }, null, requestKey(() => 'tap-1'));
};
const serverFailure = { status: 'rejected', rejection: { code: null, message: SERVER_FAILURE_MESSAGE, retryAfter: null } };

describe('odmítnutí bez vysvětlení od serveru', () => {
  it('prázdná 502 (proxy při nasazení) ukáže obecnou hlášku, ne nic', async () => {
    expect(await signIn(() => ({ status: 502 }))).toEqual(serverFailure);
  });

  it('HTML 502 z proxy ukáže obecnou hlášku, ne výpadek sítě', async () => {
    expect(await signIn(() => ({ status: 502, text: '<html><body>Bad Gateway</body></html>' }))).toEqual(serverFailure);
  });

  it('500 bez `message` ukáže obecnou hlášku a kód zachová', async () => {
    expect(await signIn(() => ({ status: 500, body: { code: 'server_error' } }))).toEqual({
      status: 'rejected',
      rejection: { code: 'server_error', message: SERVER_FAILURE_MESSAGE, retryAfter: null },
    });
  });

  it('text serveru má přednost', () => {
    expect(rejectionOf({ message: 'Kód vypršel.', code: 'invalid_code', retry_after: 30 })).toEqual({ code: 'invalid_code', message: 'Kód vypršel.', retryAfter: 30 });
  });
});

describe('kód odmítnutí z kontraktu', () => {
  const texts = { not_queued: 'Nečeká.' };

  it('známý kód najde svou hodnotu a porovnání sedí', () => {
    expect(byCode(texts, 'not_queued')).toBe('Nečeká.');
    expect(isCode('device_taken', 'device_taken')).toBe(true);
  });

  it('neznámý kód od novějšího serveru nic nerozbije', () => {
    expect(byCode(texts, 'brand_new_code')).toBeUndefined();
    expect(byCode(texts, null)).toBeUndefined();
    expect(isCode('brand_new_code', 'device_taken')).toBe(false);
    expect(isCode(null, 'device_taken')).toBe(false);
  });

  it('kód, který kontrakt nezná, se porovnat nedá', () => {
    // @ts-expect-error překlep v kódu odmítnutí shodí kontrolu typů
    expect(isCode('device_taken', 'devise_taken')).toBe(false);
  });
});
