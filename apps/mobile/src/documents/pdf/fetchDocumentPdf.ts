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

/**
 * Stáhne PDF dokladu autorizovaným klientem API (`GET /companies/{company}/documents/{document}/pdf`).
 * 404 u vystaveného dokladu znamená, že se PDF ještě renderuje; jiné odmítnutí i výpadek sítě vyhodí
 * jako `Rejection` (`answer`).
 */
export async function fetchDocumentPdf(api: ApiClient, companyId: string, documentId: string): Promise<DocumentPdf> {
  const request = api.GET('/companies/{company}/documents/{document}/pdf', {
    params: { path: { company: companyId, document: documentId } },
    parseAs: 'arrayBuffer',
  });
  try {
    const bytes = await answer(request);
    const { response } = await request;

    return { status: 'ready', bytes: new Uint8Array(bytes), fileName: fileNameOf(response, documentId) };
  } catch (error) {
    if (isRejection(error) && error.status === 404) return { status: 'preparing' };
    throw error;
  }
}
