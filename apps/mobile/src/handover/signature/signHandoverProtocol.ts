import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { multipartForm } from '@/api/multipart/multipartForm';

export type HandoverProtocol = components['schemas']['HandoverProtocolResource'];

const SIGNATURE_FILE_NAME = 'signature.png';

/** Co zákazník podepisuje: verze protokolu, celé znění výhrad (`null` = beze změny) a obrázek podpisu. */
export type SignedContent = { readonly version: number; readonly reservations: string | null; readonly png: Uint8Array };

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
      ...multipartForm(
        { version: String(content.version), ...(content.reservations === null ? {} : { reservations: content.reservations }) },
        { name: SIGNATURE_FILE_NAME, type: 'image/png', bytes: content.png },
      ),
    }),
  );
}
