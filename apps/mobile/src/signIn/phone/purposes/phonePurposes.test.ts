import { describe, expect, it } from 'vitest';
import { me } from '../../../testSupport/fakeServer';
import { signInDeps } from '../../../testSupport/signInDeps';
import { requestKey } from '../../../api/idempotency/RequestKey';
import { findPhonePurpose } from './phonePurposes';

const key = () => requestKey(() => 'tap-1');

describe('účely telefonu', () => {
  it('doplnění telefonu ověří kód na /me/identities/phone a načte uživatele znovu', async () => {
    let added = false;
    const { server, deps } = signInDeps((request) => {
      if (request.path === '/me/identities/phone') {
        added = true;

        return { status: 204 };
      }

      return { status: 200, body: { ...me, missing: added ? [] : ['phone'] } };
    });
    await deps.session.signedIn('t-1');

    expect(await findPhonePurpose('addPhone')!.submit(deps, '603118427', '482913', key())).toEqual({ status: 'signedIn' });
    expect(server.requests.find((r) => r.path === '/me/identities/phone')?.body).toEqual({ phone: '603118427', code: '482913' });
    expect(deps.session.getState()).toEqual({ status: 'signedIn', me });
  });

  it('obsazené číslo vrátí odmítnutí ze serveru', async () => {
    const { deps } = signInDeps(() => ({ status: 409, body: { message: 'Tento identifikátor už patří jinému uživateli.', code: 'identity_taken', retry_after: null } }));

    const outcome = await findPhonePurpose('addPhone')!.submit(deps, '603118427', '1', key());
    expect(outcome).toMatchObject({ status: 'rejected', rejection: { code: 'identity_taken' } });
  });

  it('registrace i přihlášení jdou na /auth/phone, neznámý účel neexistuje', async () => {
    const { server, deps } = signInDeps(() => ({ status: 422, body: { message: 'x', code: 'consents_required', retry_after: null } }));
    await findPhonePurpose('register')!.submit(deps, '603118427', '1', key());
    await findPhonePurpose('signIn')!.submit(deps, '603118427', '1', key());

    expect(server.requests.map((r) => r.path)).toEqual(['/auth/phone', '/auth/phone']);
    expect(findPhonePurpose('neznámý')).toBeUndefined();
  });
});
