import { DocumentPdfAction } from './DocumentPdfAction';
import { useOpenDocumentPdf } from './useOpenDocumentPdf';

/**
 * Otevření PDF vystaveného dokladu na místě, které zná firmu a doklad (Šuplík Doklady #292, věta po vystavení). `title`:
 * co to je („Faktura 2026000018“), kde to místo samo neříká (rozhovor, #1508).
 */
export function OpenDocumentPdf({ companyId, documentId, title = null }: { companyId: string; documentId: string; title?: string | null }) {
  const { open, busy, notice } = useOpenDocumentPdf(companyId, documentId);

  return <DocumentPdfAction onOpen={() => void open()} busy={busy} notice={notice} title={title} />;
}
