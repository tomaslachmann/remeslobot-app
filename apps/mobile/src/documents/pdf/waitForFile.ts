import type { DocumentPdf } from './fetchDocumentPdf';

/** Jak často se čekající aplikace zeptá, jestli už soubor je. */
const STEP_MS = 2000;

const pause = (signal: AbortSignal) =>
  new Promise<void>((resolve) => {
    const done = () => {
      clearTimeout(timer);
      signal.removeEventListener('abort', done);
      resolve();
    };
    const timer = setTimeout(done, STEP_MS);
    signal.addEventListener('abort', done);
  });

/**
 * Čeká na vyžádaný soubor nejvýš `timeoutMs` (#2287): ptá se jen čtením `read`, nic nevyžaduje znovu. Po vypršení,
 * nebo když čekání zruší `signal`, vrátí „připravuje se“. Chybu čtení (selhání přípravy, bez sítě) předá dál.
 */
export async function waitForFile(read: () => Promise<DocumentPdf>, timeoutMs: number, signal: AbortSignal): Promise<DocumentPdf> {
  for (let left = timeoutMs; left > 0; left -= STEP_MS) {
    await pause(signal);
    if (signal.aborted) break;
    const file = await read();
    if (file.status === 'ready') return file;
  }

  return { status: 'preparing' };
}
