import { useCallback, useState, type ComponentType } from 'react';
import { Text, View } from 'react-native';
import { OpenQuotePdf } from '@/documents/pdf/OpenQuotePdf';
import { SharePortalLink } from '@/documents/share/SharePortalLink';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { ReadStatus } from '../../../status/DrawerStatus';
import { documentsSection } from '../documentsSection';
import { detailStyles as styles, headerOf } from './detailParts';
import { QuoteRevisions, type RevisionPdfProps } from './QuoteRevisions';
import { QuoteStatus, quoteLead, quoteTitle } from './quoteHeader';
import { quoteSteps } from './quoteSteps';
import { useQuote, type Quote, type QuoteState } from './useQuote';

const texts = drawerTexts.documents.quote;

type ScreenProps = {
  companyId: string;
  quoteId: string;
  origin?: RecordOrigin | undefined;
};

/**
 * Detail nabídky `quoteId` firmy `companyId` (#292, návrh 34e): hlavička (stav, zákazník, částka a platnost), všechny verze
 * s částkou a příběh nabídky z jednoho čtení serveru (#1535). Odeslanou nabídku jde sdílet odkazem do portálu a PDF
 * verze otevřít (#1457). V adrese je jen ID, dokud se nenačte, je nadpis „Nabídka“. „Doklady“ vede do přihrádky Doklady,
 * výsledek hledání (`origin`) vrací pilulka „Hledání“.
 */
export function QuoteDetailScreen({ companyId, quoteId, origin }: ScreenProps) {
  const quote = useQuote(companyId, quoteId);
  const [now] = useState(() => new Date());
  const { back } = useRecordExits(companyId, origin, documentsSection, texts.back);
  // Stálá komponenta: překreslení rodiče (obnovení čtení) nesmí Sdílet odmontovat a ztratit mu stav.
  const Actions = useCallback(() => <SharePortalLink companyId={companyId} recordId={quoteId} />, [companyId, quoteId]);

  const Pdf = useCallback((pdf: RevisionPdfProps) => <OpenQuotePdf companyId={companyId} {...pdf} titleHidden />, [companyId]);

  return <QuoteDetailView quote={quote} year={now.getFullYear()} back={back} Actions={Actions} Pdf={Pdf} />;
}

type ViewProps = {
  quote: QuoteState;
  year: number;
  back: RecordBack;
  /** Akce nad nabídkou (Sdílet odkaz do portálu; v příbězích jen jeho podoba); komponenta, ne element, ať ji Storybook v argumentech neprochází. */
  Actions: ComponentType;
  /** Otevření PDF verze; ze stejného důvodu komponenta. */
  Pdf: ComponentType<RevisionPdfProps>;
};

/** Podoba detailu nabídky nad daty odkudkoli (obrazovka, Storybook). Koncept se nikomu neposlal, takže se nesdílí. */
export function QuoteDetailView({ quote: { data, loading, failure, retry, retryable }, year, back, Actions, Pdf }: ViewProps) {
  return (
    <DrawerPage>
      <PageHeader {...quoteHeaderOf(data, year)} title={quoteTitle(data)} back={back} />
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} retryable={retryable} loadingLabel={texts.loading} />
      {data === null ? null : (
        <>
          {data.state === 'draft' ? null : (
            <View style={styles.actions}>
              <Actions />
            </View>
          )}
          {data.decline_customer_words === null ? null : <Text style={styles.note}>{texts.declinedWords(data.decline_customer_words)}</Text>}
          <QuoteRevisions quote={data} year={year} Pdf={Pdf} />
          <QuoteStory quote={data} year={year} />
        </>
      )}
    </DrawerPage>
  );
}

function QuoteStory({ quote, year }: { quote: Quote; year: number }) {
  const steps = quoteSteps(quote, year);

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.story}
      </Text>
      {steps.length === 0 ? <Text style={styles.note}>{texts.emptyStory}</Text> : <ChapterSteps steps={steps} />}
    </>
  );
}

/** Hlavička nabídky: stav nad nadpisem a věta pod ním; nabídka, která se ještě nenačetla, hlavičku nedoplňuje. */
const quoteHeaderOf = (quote: Quote | null, year: number) => (quote === null ? {} : headerOf(<QuoteStatus quote={quote} />, quoteLead(quote, year)));
