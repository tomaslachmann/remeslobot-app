import { Directory, File, Paths } from 'expo-file-system';
import { shareAsync } from 'expo-sharing';
import type { PdfViewer } from './PdfViewer';

/**
 * PDF dokladu nebo Word dokumentu přes `expo-file-system` a `expo-sharing` (Expo SDK 58). Soubor jde do vlastní složky
 * v mezipaměti (`Paths.cache`, systém ji smí kdykoli vyčistit); před každým otevřením se složka smaže,
 * takže v telefonu zůstane nejvýš poslední otevřený soubor. Hned po otevření ho smazat nejde: `preview()`
 * se splní už po zobrazení náhledu a ten soubor dál čte. Náhled je Quick Look na iOS a `ACTION_VIEW`
 * na Androidu; když ho telefon neumí (Android bez aplikace na ten formát), otevře se nabídka sdílení.
 */
export const nativePdfViewer: PdfViewer = {
  async show(fileName, bytes, { mimeType, uti }) {
    const folder = new Directory(Paths.cache, 'document-pdf');
    if (folder.exists) folder.delete();
    folder.create({ intermediates: true });
    const file = new File(folder, fileName);
    file.create();
    await file.write(bytes);

    if (await file.canPreview({ mimeType })) await file.preview({ mimeType, title: fileName });
    else await shareAsync(file.uri, { mimeType, UTI: uti });
  },
};
