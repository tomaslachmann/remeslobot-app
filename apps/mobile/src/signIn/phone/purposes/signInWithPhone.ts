import { submitSignIn, type SignInDependencies } from '../../submitSignIn';

/** Registrace i přihlášení telefonem jdou na tentýž endpoint; o rozdílu rozhoduje server. */
export const signInWithPhone = (deps: SignInDependencies, phone: string, code: string, headers: Record<string, string>) =>
  submitSignIn(deps, 'phone', { phone, code }, [], headers);
