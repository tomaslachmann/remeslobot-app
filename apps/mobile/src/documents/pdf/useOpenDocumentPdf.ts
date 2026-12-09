import { useCallback, useRef, useState } from 'react';
import { isNetworkFailure, isRejection } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { documentPdfTexts } from './documentPdfTexts';
import { fetchDocumentPdf } from './fetchDocumentPdf';

/** Co otevření řeklo: PDF se ještě připravuje (žádná chyba), nebo čitelná chyba. */
export type DocumentPdfNotice = { kind: 'preparing' | 'failed'; text: string };

export type OpenDocumentPdf = { open: () => Promise<void>; busy: boolean; notice: DocumentPdfNotice | null };

const failureText = (error: unknown) => {
  if (isNetworkFailure(error)) return documentPdfTexts.offline;

  return isRejection(error) ? error.message : documentPdfTexts.viewerFailed;
};

/**
 * Otevře PDF vystaveného dokladu `documentId` firmy `companyId` (#1508): stáhne ho a ukáže
 * systémovým náhledem nebo sdílením (`Services.pdfViewer`). Čtení, nic se neukládá do fronty: bez
 * sítě je to chyba a další ťuknutí zkusí znovu. Ťuknutí během stahování nic nepošle. Použije ho
 * Šuplík Doklady (#292) i věta po vystavení.
 */
export function useOpenDocumentPdf(companyId: string, documentId: string): OpenDocumentPdf {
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
      const pdf = await fetchDocumentPdf(api, companyId, documentId);
      if (pdf.status === 'preparing') setNotice({ kind: 'preparing', text: documentPdfTexts.preparing });
      else await pdfViewer.show(pdf.fileName, pdf.bytes);
    } catch (error) {
      setNotice({ kind: 'failed', text: failureText(error) });
    } finally {
      running.current = false;
      setBusy(false);
    }
  }, [api, pdfViewer, companyId, documentId]);

  return { open, busy, notice };
}
