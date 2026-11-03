import type { RequestKey } from '../../../api/idempotency/RequestKey';
import { submitSignIn, type SignInDependencies } from '../../submitSignIn';

/** Registrace i přihlášení telefonem jdou na tentýž endpoint; o rozdílu rozhoduje server. */
export const signInWithPhone = (deps: SignInDependencies, phone: string, code: string, key: RequestKey) =>
  submitSignIn(deps, 'phone', { phone, code }, null, key);
