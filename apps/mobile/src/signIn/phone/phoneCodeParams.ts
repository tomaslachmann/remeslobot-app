import type { SentPhoneCode } from './requestPhoneCode';

/** Odeslaný kód v parametrech routy obrazovky kódu; expo-router nese jen texty. */
export type PhoneCodeParams = { resendAfter: string; codeLength: string };

export function phoneCodeParams({ resendAfter, codeLength }: SentPhoneCode): PhoneCodeParams {
  return { resendAfter: String(resendAfter), codeLength: String(codeLength) };
}

/**
 * Odeslaný kód zpět z parametrů routy. Bez platné délky kódu (třeba odkaz zvenku bez parametrů)
 * nemá obrazovka podle čeho vykreslit políčka, délku zná jen server (#438); proto `undefined`.
 */
export function sentPhoneCode(params: Partial<PhoneCodeParams>): SentPhoneCode | undefined {
  const codeLength = Number(params.codeLength);
  const resendAfter = Number(params.resendAfter);
  if (!Number.isInteger(codeLength) || codeLength < 1) return undefined;

  return { codeLength, resendAfter: Number.isFinite(resendAfter) ? resendAfter : 0 };
}
