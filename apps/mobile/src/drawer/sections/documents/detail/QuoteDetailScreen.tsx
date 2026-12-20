import { useState, type ComponentType, type ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { SharePortalLink } from '@/documents/share/SharePortalLink';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { ReadStatus } from '../../../status/DrawerStatus';
import { documentsSection } from '../documentsSection';
import { QuoteRevisions } from './QuoteRevisions';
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
 * s částkou a příběh nabídky z jednoho čtení serveru (#1535). Odeslanou nabídku jde sdílet odkazem do portálu. V adrese je
 * jen ID, dokud se nenačte, je nadpis „Nabídka“. „Doklady“ vede do přihrádky Doklady, výsledek hledání (`origin`) vrací pilulka „Hledání“.
 * TODO(#292): PDF nabídky, až ho server dá (zatím je PDF jen u vystavených dokladů).
 */
export function QuoteDetailScreen({ companyId, quoteId, origin }: ScreenProps) {
  const quote = useQuote(companyId, quoteId);
  const [now] = useState(() => new Date());
  const { back } = useRecordExits(companyId, origin, documentsSection, texts.back);
  const Actions = () => <SharePortalLink companyId={companyId} recordId={quoteId} />;

  return <QuoteDetailView quote={quote} year={now.getFullYear()} back={back} Actions={Actions} />;
}

type ViewProps = {
  quote: QuoteState;
  year: number;
  back: RecordBack;
  /** Akce nad nabídkou (Sdílet odkaz do portálu; v příbězích jen jeho podoba); komponenta, ne element, ať ji Storybook v argumentech neprochází. */
  Actions: ComponentType;
};

/** Podoba detailu nabídky nad daty odkudkoli (obrazovka, Storybook). Koncept se nikomu neposlal, takže se nesdílí. */
export function QuoteDetailView({ quote: { data, loading, failure, retry }, year, back, Actions }: ViewProps) {
  return (
    <DrawerPage>
      <PageHeader {...headerOf(data, year)} title={quoteTitle(data)} back={back} />
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {data === null ? null : (
        <>
          {data.state === 'draft' ? null : (
            <View style={styles.actions}>
              <Actions />
            </View>
          )}
          {data.decline_customer_words === null ? null : <Text style={styles.note}>{texts.declinedWords(data.decline_customer_words)}</Text>}
          <QuoteRevisions quote={data} year={year} />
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

/** Stav nad nadpisem a věta pod ním; nabídka, která se ještě nenačetla, hlavičku nedoplňuje. */
function headerOf(quote: Quote | null, year: number): { above?: ReactNode; lead?: string } {
  if (quote === null) return {};
  const lead = quoteLead(quote, year);

  return { above: <QuoteStatus quote={quote} />, ...(lead === undefined ? {} : { lead }) };
}

const styles = StyleSheet.create({
  actions: { gap: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
