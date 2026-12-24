import { useCallback, useRef, useState } from 'react';
import { isNetworkFailure, isRejection } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { pdfFile, type DocumentFile } from './documentFile';
import { fetchDocumentPdf, type PdfRequest } from './fetchDocumentPdf';
import type { PdfViewer } from './viewer/PdfViewer';

/** Co otevření řeklo: PDF se ještě připravuje (žádná chyba), nebo čitelná chyba. */
export type DocumentPdfNotice = { kind: 'preparing' | 'failed'; text: string };

export type OpenDocumentPdf = { open: () => Promise<void>; busy: boolean; notice: DocumentPdfNotice | null };

/** Chyba stažení: bez sítě, text serveru, jinak obecná. Chyby prohlížeče sem nepatří (viz `showInViewer`). */
const downloadFailureText = (error: unknown, { texts }: DocumentFile) => {
  if (isNetworkFailure(error)) return texts.offline;

  return isRejection(error) ? error.message : texts.viewerFailed;
};

class ViewerFailure extends Error {}

/** Nativní chyby Expo mají `code` i `message` jako odmítnutí serveru, proto se z prohlížeče převádějí hned. */
async function showInViewer(viewer: PdfViewer, fileName: string, bytes: Uint8Array, file: DocumentFile) {
  try {
    await viewer.show(fileName, bytes, file);
  } catch {
    throw new ViewerFailure();
  }
}

/**
 * Otevře PDF vystaveného dokladu `documentId` firmy `companyId` (#1508): stáhne ho a ukáže
 * systémovým náhledem nebo sdílením (`Services.pdfViewer`). Čtení, nic se neukládá do fronty: bez
 * sítě je to chyba a další ťuknutí zkusí znovu. Ťuknutí během stahování nic nepošle. Použije ho
 * Šuplík Doklady (#292) i věta po vystavení. Pro nabídku předá volající čtení konkrétní verze (`load`),
 * pro jiný formát než PDF i `file` (Word dokumentu, #2287). Obojí je stálá hodnota mimo komponentu.
 */
export function useOpenDocumentPdf(companyId: string, documentId: string, load?: PdfRequest, file: DocumentFile = pdfFile): OpenDocumentPdf {
  const { api, pdfViewer } = useServices();
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<DocumentPdfNotice | null>(null);
  const running = useRef(false);

  const open = useCallback(async () => {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setNotice(null);
    try {
      const pdf = await fetchDocumentPdf(api, companyId, documentId, load, file);
      if (pdf.status === 'preparing') setNotice({ kind: 'preparing', text: file.texts.preparing });
      else await showInViewer(pdfViewer, pdf.fileName, pdf.bytes, file);
    } catch (error) {
      setNotice({ kind: 'failed', text: error instanceof ViewerFailure ? file.texts.viewerFailed : downloadFailureText(error, file) });
    } finally {
      running.current = false;
      setBusy(false);
    }
  }, [api, pdfViewer, companyId, documentId, load, file]);

  return { open, busy, notice };
}
