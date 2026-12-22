import { Directory, File, Paths } from 'expo-file-system';
import { shareAsync } from 'expo-sharing';
import type { ArchiveSharer } from './ArchiveSharer';

const archiveFolder = () => new Directory(Paths.cache, 'company-export');

const removeArchive = () => {
  const folder = archiveFolder();
  if (folder.exists) folder.delete();
};

const downloadAndShare = async (url: string, headers: Record<string, string>): Promise<void> => {
  removeArchive();
  const folder = archiveFolder();
  folder.create({ intermediates: true });
  const file = await File.downloadFileAsync(url, folder, { headers });

  await shareAsync(file.uri, { mimeType: 'application/zip', UTI: 'public.zip-archive' });
};

/** Rozběhnuté stažení drží modul, ne obrazovka: po odchodu a návratu se na něj druhé ťuknutí napojí. */
let running: Promise<void> | null = null;

/**
 * ZIP přes `expo-file-system` a `expo-sharing` (Expo SDK 58). Stahuje se rovnou na disk, ne do
 * paměti; jméno souboru dává server (`Content-Disposition`). Jako u PDF jde do vlastní složky
 * v mezipaměti, která se maže před dalším stažením a po odhlášení; v telefonu zůstane nejvýš poslední archiv.
 */
export const nativeArchiveSharer: ArchiveSharer = {
  share(url, headers) {
    if (running !== null) return running;
    const started: Promise<void> = downloadAndShare(url, headers).finally(() => {
      if (running === started) running = null;
    });
    running = started;

    return started;
  },
  clear() {
    // Po přihlášení někoho jiného se na stažení předchozího účtu nenapojuje.
    running = null;
    removeArchive();
  },
};
