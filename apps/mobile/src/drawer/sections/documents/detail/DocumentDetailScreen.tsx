import { useState, type ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { OpenDocumentPdf } from '@/documents/pdf/OpenDocumentPdf';
import { SharePortalLink } from '@/documents/share/SharePortalLink';
import { ChapterSteps } from '@/ui/drawer/chapter/open/ChapterSteps';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { ReadStatus } from '../../../status/DrawerStatus';
import { documentsSection } from '../documentsSection';
import { documentSteps } from './documentSteps';
import { useDocumentStory, type DocumentStoryState } from './useDocumentStory';

const texts = drawerTexts.documents.detail;

type ScreenProps = {
  companyId: string;
  documentId: string;
  /** Název a podtitul řádku, ze kterého se doklad otevřel; server zatím nemá čtení celého dokladu. */
  title?: string | undefined;
  subtitle?: string | undefined;
  origin?: RecordOrigin | undefined;
};

/**
 * Detail vystaveného dokladu `documentId` firmy `companyId` (#292, návrh 34e): hlavička s názvem a podtitulem
 * z řádku, pečeť „Tohle se už nemění“, příběh dokladu a dole PDF a Sdílet odkaz do portálu. „Doklady“ vede do
 * přihrádky Doklady, výsledek hledání (`origin`) vrací pilulka „Hledání“ jako u ostatních detailů.
 */
export function DocumentDetailScreen({ companyId, documentId, title, subtitle, origin }: ScreenProps) {
  const story = useDocumentStory(companyId, documentId);
  const [now] = useState(() => new Date());
  const { back } = useRecordExits(companyId, origin, documentsSection, texts.back);

  const actions = (
    <>
      <OpenDocumentPdf companyId={companyId} documentId={documentId} />
      <SharePortalLink companyId={companyId} recordId={documentId} />
    </>
  );

  return <DocumentDetailView title={title ?? texts.fallbackTitle} subtitle={subtitle} story={story} year={now.getFullYear()} back={back} actions={actions} />;
}

type ViewProps = {
  title: string;
  subtitle?: string | undefined;
  story: DocumentStoryState;
  year: number;
  back: RecordBack;
  /** Akce nad dokladem: otevřít PDF a Sdílet odkaz do portálu (v příbězích jen jejich podoba). */
  actions: ReactNode;
};

/** Podoba detailu nad daty odkudkoli (obrazovka, Storybook); příběh se čte, PDF a Sdílet jsou akce nad dokladem. */
export function DocumentDetailView({ title, subtitle, story, year, back, actions }: ViewProps) {
  const { data, loading, failure, retry } = story;
  const steps = data === null ? [] : documentSteps(data, year);

  return (
    <DrawerPage>
      <PageHeader title={title} {...(subtitle === undefined ? {} : { lead: subtitle })} back={back} />
      <InfoStrip kind="info" message={texts.seal} />
      <View style={styles.actions}>{actions}</View>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.story}
      </Text>
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {data === null ? null : steps.length === 0 ? <Text style={styles.note}>{texts.emptyStory}</Text> : <ChapterSteps steps={steps} />}
    </DrawerPage>
  );
}

const styles = StyleSheet.create({
  actions: { gap: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
