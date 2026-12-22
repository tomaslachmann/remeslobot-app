import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { RequestKey } from '@/api/idempotency/RequestKey';

export type HandoverProtocol = components['schemas']['HandoverProtocolResource'];

/** Oddělovač částí formuláře. Stálý, ať opakování téže akce nese stejné tělo; v obrázku podpisu se taková řada bajtů nevyskytne. */
const BOUNDARY = 'remeslobot-handover-signature-5d1c7e0a94b34f6e8a2b';

const SIGNATURE_FILE_NAME = 'signature.png';

/** Co zákazník podepisuje: verze protokolu, celé znění výhrad (`null` = beze změny) a obrázek podpisu. */
export type SignedContent = { readonly version: number; readonly reservations: string | null; readonly png: Uint8Array };

const utf8 = (text: string) => new TextEncoder().encode(text);

const textField = (name: string, value: string) => `--${BOUNDARY}\r\nContent-Disposition: form-data; name="${name}"\r\n\r\n${value}\r\n`;

/**
 * Tělo `multipart/form-data` s verzí protokolu, výhradami a obrázkem podpisu jako bajty. Skládá se ručně: `FormData`
 * v React Native bere soubor jen jako adresu na disku a `fetch` z Expo ji neumí, kdežto bajty pošle každý `fetch`.
 */
export function signatureForm({ version, reservations, png }: SignedContent): Uint8Array {
  const head = utf8(
    textField('version', String(version)) +
      (reservations === null ? '' : textField('reservations', reservations)) +
      `--${BOUNDARY}\r\nContent-Disposition: form-data; name="file"; filename="${SIGNATURE_FILE_NAME}"\r\nContent-Type: image/png\r\n\r\n`,
  );
  const tail = utf8(`\r\n--${BOUNDARY}--\r\n`);
  const body = new Uint8Array(head.length + png.length + tail.length);
  body.set(head, 0);
  body.set(png, head.length);
  body.set(tail, head.length + png.length);

  return body;
}

/**
 * Uloží podpis zákazníka k protokolu `protocolId` firmy `companyId` ve verzi, kterou zákazník viděl
 * (`POST /companies/{company}/handover-protocols/{protocol}/signature`, #1951) a vrátí podepsaný protokol. Výhrady
 * nahradí ty v protokolu, `null` je nechá, jak jsou. Odmítnutí serveru (už podepsaný, zastaralá verze, zakázka
 * ztracená nebo zrušená, soubor) vyhodí jako `Rejection`.
 */
export function signHandoverProtocol(api: ApiClient, companyId: string, protocolId: string, content: SignedContent, key: RequestKey): Promise<HandoverProtocol> {
  return answer(
    api.POST('/companies/{company}/handover-protocols/{protocol}/signature', {
      params: { path: { company: companyId, protocol: protocolId }, header: key.headers() },
      body: { version: content.version, file: SIGNATURE_FILE_NAME },
      bodySerializer: () => signatureForm(content),
      headers: { 'Content-Type': `multipart/form-data; boundary=${BOUNDARY}` },
    }),
  );
}
