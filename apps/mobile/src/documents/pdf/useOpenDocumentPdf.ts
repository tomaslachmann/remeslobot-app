import { useCallback, useEffect, useRef, useState } from 'react';
import { isNetworkFailure, isRejection } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { pdfFile, type DocumentFile } from './documentFile';
import { fetchDocumentPdf, readDocumentPdf, type PdfRequest } from './fetchDocumentPdf';
import type { PdfViewer } from './viewer/PdfViewer';
import { waitForFile } from './waitForFile';

/** Co otevření řeklo: PDF se ještě připravuje (žádná chyba), nebo čitelná chyba. */
export type DocumentPdfNotice = { kind: 'preparing' | 'failed'; text: string };

export type OpenDocumentPdf = {
  open: () => Promise<void>;
  busy: boolean;
  notice: DocumentPdfNotice | null;
  /** Popisek pro čtečku, dokud se čeká na vyžádaný soubor; jinak null. */
  waiting: string | null;
};

/** Chyba stažení: bez sítě, text serveru, jinak obecná. Chyby prohlížeče sem nepatří (viz `showInViewer`). */
const downloadFailureText = (error: unknown, { texts }: DocumentFile) => {
  if (isNetworkFailure(error)) return texts.offline;

  return isRejection(error) ? error.message : texts.viewerFailed;
};

class ViewerFailure extends Error {}

/**
 * Platí poslední ťuknutí v celé aplikaci: starší otevření už nic neukáže ani neotevře. Prohlížeč před
 * otevřením maže předchozí soubor, takže pozdě dočkaný Word by ho smazal pod otevřeným náhledem.
 */
let latestTap: AbortController | null = null;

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
 * Na soubor s `file.wait` se po vyžádání počká a otevře se sám. Odchod z obrazovky (`onScreen` false
 * nebo odpojení) i další ťuknutí jinde otevření zruší: nic se už nečeká, neukáže ani neotevře.
 */
export function useOpenDocumentPdf(companyId: string, documentId: string, load?: PdfRequest, file: DocumentFile = pdfFile, onScreen = true): OpenDocumentPdf {
  const { api, pdfViewer } = useServices();
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<DocumentPdfNotice | null>(null);
  const [waiting, setWaiting] = useState<string | null>(null);
  const running = useRef(false);
  const leaving = useRef<AbortController | null>(null);

  useEffect(() => () => leaving.current?.abort(), [onScreen, companyId, documentId]);

  const open = useCallback(async () => {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setNotice(null);
    latestTap?.abort();
    const { signal } = (leaving.current = latestTap = new AbortController());
    const tappedAt = Date.now();
    try {
      let pdf = await fetchDocumentPdf(api, companyId, documentId, load, file);
      if (pdf.status === 'preparing' && file.wait) {
        if (!signal.aborted) setWaiting(file.wait.label);
        pdf = await waitForFile(() => readDocumentPdf(api, companyId, documentId, load, file), tappedAt + file.wait.timeoutMs, signal);
      }
      if (signal.aborted) return;
      if (pdf.status === 'preparing') setNotice({ kind: 'preparing', text: file.texts.preparing });
      else await showInViewer(pdfViewer, pdf.fileName, pdf.bytes, pdf.file);
    } catch (error) {
      if (signal.aborted) return;
      setNotice({ kind: 'failed', text: error instanceof ViewerFailure ? file.texts.viewerFailed : downloadFailureText(error, file) });
    } finally {
      running.current = false;
      setBusy(false);
      setWaiting(null);
    }
  }, [api, pdfViewer, companyId, documentId, load, file]);

  return { open, busy, notice, waiting };
}
