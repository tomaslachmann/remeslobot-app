import { DeviceIdentity } from '@/device/DeviceIdentity';
import { Session } from '@/session/Session';
import { PendingRegistration } from '@/signIn/SignInCredentials';
import type { SignInDependencies } from '@/signIn/submitSignIn';
import { fakeServer, memoryStore } from './fakeServer';

/** Závislosti přihlášení nad falešným serverem; ID zařízení `device-1`, `device-2`… */
export function signInDeps(handler: Parameters<typeof fakeServer>[0], options?: Parameters<typeof fakeServer>[1]) {
  const server = fakeServer(handler, options);
  const store = memoryStore();
  let devices = 0;
  const deps: SignInDependencies = {
    api: server.api,
    device: new DeviceIdentity(store, () => `device-${++devices}`, 'ios'),
    session: new Session(store, server.api),
    pending: new PendingRegistration(),
  };

  return { server, store, deps };
}
