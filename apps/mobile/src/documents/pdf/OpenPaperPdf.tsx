import type { ApiClient } from '@remeslobot/contracts';
import { useIsFocused } from 'expo-router';
import { View } from 'react-native';
import { spacing } from '@/ui/theme';
import { DocumentPdfAction } from './DocumentPdfAction';
import { paperWordFile, pdfFile, type DocumentFile } from './documentFile';
import type { PdfRequest } from './fetchDocumentPdf';
import { useOpenDocumentPdf } from './useOpenDocumentPdf';

/** PDF poslední verze dokumentu. Stálá funkce mimo komponentu, ať se `open` při překreslení nemění. */
const paperRequest: PdfRequest = (api: ApiClient, company: string, paper: string) =>
  api.GET('/companies/{company}/papers/{paper}/pdf', { params: { path: { company, paper } }, parseAs: 'arrayBuffer' });

/** Word poslední verze dokumentu (#2287). */
const wordRequest: PdfRequest = (api: ApiClient, company: string, paper: string) =>
  api.GET('/companies/{company}/papers/{paper}/files/{format}', { params: { path: { company, paper, format: 'docx' } }, parseAs: 'arrayBuffer' });

type Props = { companyId: string; paperId: string; title: string };

/**
 * Otevření PDF dokumentu (#2286) a stažení Wordu (#2287) pod jeho kartou v rozhovoru a pod řádkem
 * v detailu zakázky a člověka. `title` uslyší čtečka v popisku tlačítek.
 */
export function OpenPaperPdf(props: Props) {
  return (
    <View style={{ gap: spacing.s }}>
      <PaperFileAction {...props} load={paperRequest} file={pdfFile} />
      <PaperFileAction {...props} load={wordRequest} file={paperWordFile} />
    </View>
  );
}

function PaperFileAction({ companyId, paperId, title, load, file }: Props & { load: PdfRequest; file: DocumentFile }) {
  // Jiná obrazovka přes tuhle čekání na soubor zruší, ať se neotevře někde jinde.
  const focused = useIsFocused();
  const { open, busy, notice, waiting } = useOpenDocumentPdf(companyId, paperId, load, file, focused);

  return <DocumentPdfAction title={title} titleHidden busy={busy} notice={notice} waiting={waiting} file={file} onOpen={() => void open()} />;
}
