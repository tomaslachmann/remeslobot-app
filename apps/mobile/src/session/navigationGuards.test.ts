import { expect, it } from 'vitest';
import { me } from '../testSupport/fakeServer';
import { navigationGuards } from './navigationGuards';
import type { SessionState } from './Session';

it.each<[SessionState, ReturnType<typeof navigationGuards>]>([
  [{ status: 'restoring' }, { signedOut: true, unreachable: false, missingPhone: false, ready: false }],
  [{ status: 'signedOut' }, { signedOut: true, unreachable: false, missingPhone: false, ready: false }],
  [{ status: 'unreachable' }, { signedOut: false, unreachable: true, missingPhone: false, ready: false }],
  [{ status: 'signedIn', me: { ...me, missing: ['phone'] } }, { signedOut: false, unreachable: false, missingPhone: true, ready: false }],
  [{ status: 'signedIn', me }, { signedOut: false, unreachable: false, missingPhone: false, ready: true }],
])('stav %o otevře právě jednu část aplikace', (state, guards) => {
  expect(navigationGuards(state)).toEqual(guards);
});
