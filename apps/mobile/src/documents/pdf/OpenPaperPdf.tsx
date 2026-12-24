import type { ApiClient } from '@remeslobot/contracts';
import { DocumentPdfAction } from './DocumentPdfAction';
import type { PdfRequest } from './fetchDocumentPdf';
import { useOpenDocumentPdf } from './useOpenDocumentPdf';

/** PDF poslední verze dokumentu. Stálá funkce mimo komponentu, ať se `open` při překreslení nemění. */
const paperRequest: PdfRequest = (api: ApiClient, company: string, paper: string) =>
  api.GET('/companies/{company}/papers/{paper}/pdf', { params: { path: { company, paper } }, parseAs: 'arrayBuffer' });

/** Otevření PDF dokumentu (#2286) pod jeho kartou v rozhovoru a pod řádkem v detailu zakázky a člověka. `title` uslyší čtečka v popisku tlačítka. */
export function OpenPaperPdf({ companyId, paperId, title }: { companyId: string; paperId: string; title: string }) {
  const { open, busy, notice } = useOpenDocumentPdf(companyId, paperId, paperRequest);

  return <DocumentPdfAction title={title} titleHidden busy={busy} notice={notice} onOpen={() => void open()} />;
}
