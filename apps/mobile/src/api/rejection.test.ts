import { describe, expect, it } from 'vitest';
import { submitSignIn } from '../signIn/submitSignIn';
import { signInDeps } from '../testSupport/signInDeps';
import { requestKey } from './idempotency/RequestKey';
import { rejectionOf, SERVER_FAILURE_MESSAGE } from './rejection';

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
