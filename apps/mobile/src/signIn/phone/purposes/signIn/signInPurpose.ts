import type { PhonePurpose } from '../PhonePurpose';
import { signInWithPhone } from '../signInWithPhone';

export const signInPurpose: PhonePurpose = {
  name: 'signIn',
  phoneTitle: 'Přihlášení. Tvoje číslo?',
  phoneSubtitle: 'Pošleme ti kód do SMS.',
  submit: signInWithPhone,
};
