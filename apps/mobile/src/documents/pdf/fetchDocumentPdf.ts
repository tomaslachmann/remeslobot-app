import type { ApiClient } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { isRejection } from '@/api/rejection';
import { pdfFile, type DocumentFile } from './documentFile';

/** PDF vystaveného dokladu: bajty a jméno souboru (tištěné číslo dokladu), nebo „ještě se připravuje“. */
export type DocumentPdf = { status: 'ready'; bytes: Uint8Array; fileName: string; file: DocumentFile } | { status: 'preparing' };

/**
 * Jméno z `Content-Disposition` (`inline; filename=2026000015.pdf`, #1453). Hlavička je strukturovaná,
 * jméno se navíc omezí na znaky bezpečné pro soubor; bez něj zůstane ID dokladu.
 */
function fileNameOf(response: Response | undefined, documentId: string, extension: string): string {
  const name = response?.headers.get('Content-Disposition')?.match(/filename="?([^";]+)"?/)?.[1];

  return name !== undefined && /^[A-Za-z0-9._-]+$/.test(name) && name.endsWith(`.${extension}`) ? name : `${documentId}.${extension}`;
}

const documentRequest = (api: ApiClient, company: string, document: string) =>
  api.GET('/companies/{company}/documents/{document}/pdf', { params: { path: { company, document } }, parseAs: 'arrayBuffer' });

export type PdfRequest = typeof documentRequest;

/** Vždy konkrétní uložená verze. Nové odeslání nesmí změnit PDF pod otevřeným řádkem. */
export const quoteRevisionRequest: PdfRequest = (api: ApiClient, company: string, revision: string) =>
  api.GET('/companies/{company}/quote-revisions/{revision}/pdf', { params: { path: { company, revision } }, parseAs: 'arrayBuffer' });

/** Jedno čtení souboru `file` autorizovaným klientem; 404 znamená, že ještě není dostupný. */
export async function readDocumentPdf(api: ApiClient, companyId: string, documentId: string, load = documentRequest, file: DocumentFile = pdfFile): Promise<DocumentPdf> {
  const request = load(api, companyId, documentId);
  try {
    const bytes = await answer(request);
    const { response } = await request;

    const actual = { ...file, ...file.byContentType?.[response?.headers.get('Content-Type') ?? ''] };

    return { status: 'ready', bytes: new Uint8Array(bytes), fileName: fileNameOf(response, documentId, actual.extension), file: actual };
  } catch (error) {
    if (!isRejection(error) || error.status !== 404) throw error;

    return { status: 'preparing' };
  }
}

/** Společné stažení: čtení, a když soubor ještě není a sám nevzniká, vyžádání. */
export async function fetchDocumentPdf(api: ApiClient, companyId: string, documentId: string, load = documentRequest, file: DocumentFile = pdfFile): Promise<DocumentPdf> {
  const result = await readDocumentPdf(api, companyId, documentId, load, file);
  if (result.status === 'preparing') await file.order?.(api, companyId, documentId);

  return result;
}
