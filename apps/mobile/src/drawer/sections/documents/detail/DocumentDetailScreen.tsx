import { useCallback, useState, type ComponentType } from 'react';
import { Text, View } from 'react-native';
import { OpenDocumentPdf } from '@/documents/pdf/OpenDocumentPdf';
import { SharePortalLink } from '@/documents/share/SharePortalLink';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { ReadStatus } from '../../../status/DrawerStatus';
import { documentsSection } from '../documentsSection';
import { detailStyles as styles, headerOf } from './detailParts';
import { documentSteps } from './documentSteps';
import { InvoiceStatus, invoiceLead, invoiceTitle } from './invoiceHeader';
import { useInvoice, type Invoice, type InvoiceState } from './useInvoice';
import { useDocumentStory, type DocumentStoryState } from './useDocumentStory';

const texts = drawerTexts.documents.detail;

type ScreenProps = {
  companyId: string;
  documentId: string;
  origin?: RecordOrigin | undefined;
};

/**
 * Detail vystaveného dokladu `documentId` firmy `companyId` (#292, návrh 34e): hlavička, pečeť „Tohle se už nemění“
 * (až když se příběh načetl), příběh dokladu a PDF a Sdílet odkaz do portálu. Hlavička (číslo, odběratel, částka, splatnost, stav
 * úhrady) je z čtení faktury podle ID (#2066); v adrese je jen ID, dokud se nenačte, je nadpis „Doklad“. „Doklady“ vede do
 * přihrádky Doklady, výsledek hledání (`origin`) vrací pilulka „Hledání“ jako u ostatních detailů.
 */
export function DocumentDetailScreen({ companyId, documentId, origin }: ScreenProps) {
  const story = useDocumentStory(companyId, documentId);
  const invoice = useInvoice(companyId, documentId);
  const [now] = useState(() => new Date());
  const { back } = useRecordExits(companyId, origin, documentsSection, texts.back);

  // Stálá komponenta: překreslení rodiče (obnovení čtení) nesmí Sdílet odmontovat a ztratit mu stav.
  const Actions = useCallback(
    () => (
      <>
        <OpenDocumentPdf companyId={companyId} documentId={documentId} />
        <SharePortalLink companyId={companyId} recordId={documentId} />
      </>
    ),
    [companyId, documentId],
  );

  return <DocumentDetailView invoice={invoice} story={story} year={now.getFullYear()} back={back} Actions={Actions} />;
}

type ViewProps = {
  invoice: InvoiceState;
  story: DocumentStoryState;
  year: number;
  back: RecordBack;
  /** Akce nad dokladem: otevřít PDF a Sdílet odkaz do portálu (v příbězích jen jejich podoba); komponenta, ne element, ať ji Storybook v argumentech neprochází. */
  Actions: ComponentType;
};

/** Podoba detailu nad daty odkudkoli (obrazovka, Storybook); příběh se čte, PDF a Sdílet jsou akce nad dokladem. */
export function DocumentDetailView({ invoice, story, year, back, Actions }: ViewProps) {
  const { data } = story;
  const header = invoice.data;
  const steps = data === null ? [] : documentSteps(data, year);

  return (
    <DrawerPage>
      <PageHeader {...invoiceHeaderOf(header, year)} title={invoiceTitle(header)} back={back} />
      <ReadStatus loaded={header !== null} loading={invoice.loading} failure={invoice.failure} retry={invoice.retry} retryable={invoice.retryable} loadingLabel={texts.loading} />
      {header === null ? null : (
        <>
          <InfoStrip kind="info" message={texts.seal} />
          <View style={styles.actions}>
            <Actions />
          </View>
          <Text accessibilityRole="header" style={styles.heading}>
            {texts.story}
          </Text>
          <ReadStatus loaded={data !== null} loading={story.loading} failure={story.failure} retry={story.retry} retryable={story.retryable} loadingLabel={texts.loadingStory} />
          {data === null ? null : steps.length === 0 ? <Text style={styles.note}>{texts.emptyStory}</Text> : <ChapterSteps steps={steps} />}
        </>
      )}
    </DrawerPage>
  );
}

/** Hlavička faktury: stav úhrady nad nadpisem a věta pod ním; faktura, která se ještě nenačetla, hlavičku nedoplňuje. */
const invoiceHeaderOf = (invoice: Invoice | null, year: number) => (invoice === null ? {} : headerOf(<InvoiceStatus invoice={invoice} />, invoiceLead(invoice, year)));
