import type { PhonePurpose } from '@/signIn/phone/purposes/PhonePurpose';
import { signInWithPhone } from '@/signIn/phone/purposes/signInWithPhone';

export const signInPurpose: PhonePurpose = {
  name: 'signIn',
  phoneTitle: 'Přihlášení. Tvoje číslo?',
  phoneSubtitle: 'Pošleme ti kód do SMS.',
  submit: signInWithPhone,
};
