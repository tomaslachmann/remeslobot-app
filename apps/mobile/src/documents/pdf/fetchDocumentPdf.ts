import type { ApiClient } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { isRejection } from '@/api/rejection';

/** PDF vystaveného dokladu: bajty a jméno souboru (tištěné číslo dokladu), nebo „ještě se připravuje“. */
export type DocumentPdf = { status: 'ready'; bytes: Uint8Array; fileName: string } | { status: 'preparing' };

/**
 * Jméno z `Content-Disposition` (`inline; filename=2026000015.pdf`, #1453). Hlavička je strukturovaná,
 * jméno se navíc omezí na znaky bezpečné pro soubor; bez něj zůstane ID dokladu.
 */
function fileNameOf(response: Response | undefined, documentId: string): string {
  const name = response?.headers.get('Content-Disposition')?.match(/filename="?([^";]+)"?/)?.[1];

  return name !== undefined && /^[A-Za-z0-9._-]+\.pdf$/.test(name) ? name : `${documentId}.pdf`;
}

const documentRequest = (api: ApiClient, company: string, document: string) =>
  api.GET('/companies/{company}/documents/{document}/pdf', { params: { path: { company, document } }, parseAs: 'arrayBuffer' });

export type PdfRequest = typeof documentRequest;

/** Vždy konkrétní uložená verze. Nové odeslání nesmí změnit PDF pod otevřeným řádkem. */
export const quoteRevisionRequest: PdfRequest = (api: ApiClient, company: string, revision: string) =>
  api.GET('/companies/{company}/quote-revisions/{revision}/pdf', { params: { path: { company, revision } }, parseAs: 'arrayBuffer' });

/** Společné stažení PDF autorizovaným klientem. Při 404 ještě není soubor dostupný. */
export async function fetchDocumentPdf(api: ApiClient, companyId: string, documentId: string, load = documentRequest): Promise<DocumentPdf> {
  const request = load(api, companyId, documentId);
  try {
    const bytes = await answer(request);
    const { response } = await request;

    return { status: 'ready', bytes: new Uint8Array(bytes), fileName: fileNameOf(response, documentId) };
  } catch (error) {
    if (isRejection(error) && error.status === 404) return { status: 'preparing' };
    throw error;
  }
}
