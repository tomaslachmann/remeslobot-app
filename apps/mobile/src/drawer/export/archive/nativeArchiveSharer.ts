import { Directory, File, Paths } from 'expo-file-system';
import { shareAsync } from 'expo-sharing';
import type { ArchiveSharer } from './ArchiveSharer';

/**
 * ZIP přes `expo-file-system` a `expo-sharing` (Expo SDK 58). Stahuje se rovnou na disk, ne do
 * paměti; jméno souboru dává server (`Content-Disposition`). Jako u PDF jde do vlastní složky
 * v mezipaměti, která se před dalším stažením smaže, takže v telefonu zůstane nejvýš poslední archiv.
 */
export const nativeArchiveSharer: ArchiveSharer = {
  async share(url, headers) {
    const folder = new Directory(Paths.cache, 'company-export');
    if (folder.exists) folder.delete();
    folder.create({ intermediates: true });
    const file = await File.downloadFileAsync(url, folder, { headers });

    await shareAsync(file.uri, { mimeType: 'application/zip', UTI: 'public.zip-archive' });
  },
};
