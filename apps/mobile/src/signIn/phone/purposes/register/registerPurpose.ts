import type { PhonePurpose } from '../PhonePurpose';
import { signInWithPhone } from '../signInWithPhone';

export const registerPurpose: PhonePurpose = {
  name: 'register',
  phoneTitle: 'Na jaké číslo ti máme poslat kód?',
  phoneSubtitle: 'Stejné číslo bude asistent používat i pro hovory se zákazníky.',
  submit: signInWithPhone,
};
