import type { DocumentFile } from '../documentFile';

/**
 * Otevře soubor v telefonu: systémový náhled, nebo nabídka sdílení. Soubor je jen dočasný (#1508).
 * Port, ať hook jde vyzkoušet bez nativních modulů; v aplikaci `nativePdfViewer`.
 */
export type PdfViewer = {
  show: (fileName: string, bytes: Uint8Array, file: DocumentFile) => Promise<void>;
};
