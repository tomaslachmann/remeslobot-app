import { DocumentPdfAction } from './DocumentPdfAction';
import { quoteRevisionRequest } from './fetchDocumentPdf';
import { useOpenDocumentPdf } from './useOpenDocumentPdf';

export type QuotePdfProps = { companyId: string; revision: string; title: string; titleHidden?: boolean };

/**
 * Otevření PDF odeslané verze nabídky `revision` (#1457): v detailu zakázky i v detailu nabídky. `title` („Verze 2“)
 * stojí nad tlačítkem a čtečka ho slyší v popisku, ať tlačítka pod sebou rozliší. `titleHidden`: verzi už říká řádek nad
 * tlačítkem, `title` je jen v popisku.
 */
export function OpenQuotePdf({ companyId, revision, title, titleHidden = false }: QuotePdfProps) {
  const { open, busy, notice } = useOpenDocumentPdf(companyId, revision, quoteRevisionRequest);

  return <DocumentPdfAction title={title} titleHidden={titleHidden} busy={busy} notice={notice} onOpen={() => void open()} />;
}
