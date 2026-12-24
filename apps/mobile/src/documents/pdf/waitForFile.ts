import type { DocumentPdf } from './fetchDocumentPdf';

/** Jak často se čekající aplikace zeptá, jestli už soubor je. */
const STEP_MS = 2000;

const pause = (signal: AbortSignal) =>
  new Promise<void>((resolve) => {
    // Na už zrušeném signálu posluchač nezazní, časovač by zbytečně doběhl.
    if (signal.aborted) return resolve();
    const done = () => {
      clearTimeout(timer);
      signal.removeEventListener('abort', done);
      resolve();
    };
    const timer = setTimeout(done, STEP_MS);
    signal.addEventListener('abort', done);
  });

const preparing: DocumentPdf = { status: 'preparing' };

/**
 * Čeká na vyžádaný soubor do času `deadline` (#2287): ptá se jen čtením `read`, nic nevyžaduje znovu. Po termínu,
 * nebo když čekání zruší `signal`, vrátí „připravuje se“. Chybu čtení (selhání přípravy, bez sítě) předá dál.
 * Termín je podle hodin: po návratu z jiné aplikace, kde časovače stály, se už nečeká a pozdní odpověď ani chyba
 * se nepoužije.
 */
export async function waitForFile(read: () => Promise<DocumentPdf>, deadline: number, signal: AbortSignal): Promise<DocumentPdf> {
  // Poslední dotaz smí odejít v termínu, jeho odpověď má ještě jeden krok na cestu.
  const late = () => Date.now() > deadline + STEP_MS;
  for (;;) {
    await pause(signal);
    if (signal.aborted || Date.now() > deadline) return preparing;
    try {
      const file = await read();
      if (late()) return preparing;
      if (file.status === 'ready') return file;
    } catch (error) {
      if (late()) return preparing;
      throw error;
    }
  }
}
