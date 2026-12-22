import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { RequestKey } from '@/api/idempotency/RequestKey';

export type HandoverProtocol = components['schemas']['HandoverProtocolResource'];

/** Oddělovač částí formuláře. Stálý, ať opakování téže akce nese stejné tělo; v obrázku podpisu se taková řada bajtů nevyskytne. */
const BOUNDARY = 'remeslobot-handover-signature-5d1c7e0a94b34f6e8a2b';

const SIGNATURE_FILE_NAME = 'signature.png';

const ascii = (text: string) => Uint8Array.from(text, (char) => char.charCodeAt(0));

/**
 * Tělo `multipart/form-data` s verzí protokolu a obrázkem podpisu jako bajty. Skládá se ručně: `FormData`
 * v React Native bere soubor jen jako adresu na disku a `fetch` z Expo ji neumí, kdežto bajty pošle každý `fetch`.
 * Všechno kromě obrázku je ASCII.
 */
export function signatureForm(version: number, png: Uint8Array): Uint8Array {
  const head = ascii(
    `--${BOUNDARY}\r\nContent-Disposition: form-data; name="version"\r\n\r\n${version}\r\n` +
      `--${BOUNDARY}\r\nContent-Disposition: form-data; name="file"; filename="${SIGNATURE_FILE_NAME}"\r\nContent-Type: image/png\r\n\r\n`,
  );
  const tail = ascii(`\r\n--${BOUNDARY}--\r\n`);
  const body = new Uint8Array(head.length + png.length + tail.length);
  body.set(head, 0);
  body.set(png, head.length);
  body.set(tail, head.length + png.length);

  return body;
}

/**
 * Uloží podpis zákazníka k protokolu `protocolId` firmy `companyId` ve verzi, kterou zákazník viděl
 * (`POST /companies/{company}/handover-protocols/{protocol}/signature`, #1951) a vrátí podepsaný protokol. Výhrady
 * se neposílají, zůstanou, jak v protokolu jsou. Odmítnutí serveru (už podepsaný, zastaralá verze, zakázka
 * ztracená nebo zrušená, soubor) vyhodí jako `Rejection`.
 */
export function signHandoverProtocol(api: ApiClient, companyId: string, protocolId: string, version: number, png: Uint8Array, key: RequestKey): Promise<HandoverProtocol> {
  return answer(
    api.POST('/companies/{company}/handover-protocols/{protocol}/signature', {
      params: { path: { company: companyId, protocol: protocolId }, header: key.headers() },
      body: { version, file: SIGNATURE_FILE_NAME },
      bodySerializer: () => signatureForm(version, png),
      headers: { 'Content-Type': `multipart/form-data; boundary=${BOUNDARY}` },
    }),
  );
}
