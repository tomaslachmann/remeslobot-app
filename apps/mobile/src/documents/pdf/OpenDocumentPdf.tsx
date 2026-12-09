import { DocumentPdfAction } from './DocumentPdfAction';
import { useOpenDocumentPdf } from './useOpenDocumentPdf';

/** Otevření PDF vystaveného dokladu na místě, které zná firmu a doklad (Šuplík Doklady #292, věta po vystavení). */
export function OpenDocumentPdf({ companyId, documentId }: { companyId: string; documentId: string }) {
  const { open, busy, notice } = useOpenDocumentPdf(companyId, documentId);

  return <DocumentPdfAction onOpen={() => void open()} busy={busy} notice={notice} />;
}
