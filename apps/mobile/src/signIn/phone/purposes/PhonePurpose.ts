import type { RequestKey } from '../../../api/idempotency/RequestKey';
import type { SignInDependencies, SignInOutcome } from '../../submitSignIn';

/**
 * K čemu se zadává telefon a kód z SMS: registrace, přihlášení, nebo doplnění telefonu po
 * přihlášení přes Apple či Google. Obrazovky čísla a kódu jsou společné, liší se jen texty
 * a tím, kam kód odejde. Nový účel = nový modul a registrace v `phonePurposes`.
 */
export interface PhonePurpose {
  readonly name: string;
  readonly phoneTitle: string;
  readonly phoneSubtitle: string;
  /** Výpadek sítě vyhodí výjimku. */
  submit(deps: SignInDependencies, phone: string, code: string, key: RequestKey): Promise<SignInOutcome>;
}
