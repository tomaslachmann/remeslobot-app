import type { PhonePurpose } from './PhonePurpose';
import { addPhonePurpose } from './addPhone/addPhonePurpose';
import { registerPurpose } from './register/registerPurpose';
import { signInPurpose } from './signIn/signInPurpose';

const phonePurposes: readonly PhonePurpose[] = [registerPurpose, signInPurpose, addPhonePurpose];

/** Účel z parametru trasy; neznámý účel = `undefined`. */
export function findPhonePurpose(name: string | undefined): PhonePurpose | undefined {
  return phonePurposes.find((purpose) => purpose.name === name);
}
