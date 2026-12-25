import type { ApiClient } from '@remeslobot/contracts';
import { apiBaseUrl } from '@/api/baseUrl';
import type { DocumentFile } from '@/documents/pdf/documentFile';
import type { PdfRequest } from '@/documents/pdf/fetchDocumentPdf';

const failed = 'Fotku se nepodařilo načíst.';

/** Texty fotky účtenky u nákladu (#1548). Znění kromě `failed` je volba agenta, ke kontrole zakladatelem. */
export const receiptPhotoTexts = {
  spoken: (title: string) => `${title}, s fotkou účtenky`,
  openHint: 'Otevře fotku účtenky.',
  failed,
};

/** Fotka účtenky pro systémový náhled. Skutečný formát určí `Content-Type` odpovědi, bez něj platí JPEG. */
export const receiptPhotoFile: DocumentFile = {
  extension: 'jpg',
  mimeType: 'image/jpeg',
  uti: 'public.jpeg',
  byContentType: {
    'image/png': { extension: 'png', mimeType: 'image/png', uti: 'public.png' },
    'image/webp': { extension: 'webp', mimeType: 'image/webp', uti: 'org.webmproject.webp' },
  },
  texts: {
    open: receiptPhotoTexts.openHint,
    openHint: receiptPhotoTexts.openHint,
    // 404: soubor už není (smazaný) nebo ještě neprošel kontrolou.
    preparing: failed,
    offline: 'Bez připojení fotku nenačtu. Zkus to, až budeš online.',
    viewerFailed: 'Fotku se v telefonu nepodařilo otevřít. Zkus to znovu.',
  },
};

/** Stažení souboru firmy autorizovaným klientem, pro celou fotku. */
export const fileRequest: PdfRequest = (api: ApiClient, company: string, file: string) =>
  api.GET('/companies/{company}/files/{file}', { params: { path: { company, file } }, parseAs: 'arrayBuffer' });

/** Zdroj miniatury: `Image` si ho čte sama, proto adresa a hlavička s tokenem místo klienta API. */
export const receiptSource = (companyId: string, fileId: string, token: string | null) => ({
  uri: `${apiBaseUrl}/companies/${companyId}/files/${fileId}`,
  headers: { Authorization: `Bearer ${token ?? ''}` },
});
