import type { ComponentType } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { dayOf } from '@/time/calendar/dayOf';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../../drawerTexts';
import type { Quote } from './useQuote';

const texts = drawerTexts.documents.quote;

type Revision = Quote['revisions'][number];

/** Otevření PDF jedné verze (obrazovka stahuje, v příbězích jen jeho podoba). */
export type RevisionPdfProps = { revision: string; title: string };

/** Podtitulek verze: kdy odešla, že ji zákazník přijal a že ji vidí (jen odeslaná verze, koncept zákazník nevidí); co verze nemá (koncept bez odeslání), v něm není. */
function revisionNote({ sent_at, accepted, revision_no }: Revision, shown: number, year: number): string | undefined {
  const parts = [sent_at === null ? null : dayOf(sent_at, year), accepted ? texts.accepted : null, revision_no === shown && sent_at !== null ? texts.shown : null].filter((part) => part !== null);

  return parts.length === 0 ? undefined : parts.join(' · ');
}

/**
 * Všechny verze nabídky od první, každá s částkou k úhradě (návrh 34e). Verzi, kterou zákazník vidí, a přijatou verzi říká podtitulek;
 * nad zobrazenou verzí může ležet neodeslaná úprava. Řád verzí a částky jsou ze serveru, aplikace nic nepočítá.
 * Verze s hotovým PDF má pod sebou jeho otevření (#1457); bez PDF (koncept, připravuje se) nic.
 */
export function QuoteRevisions({ quote, year, Pdf }: { quote: Quote; year: number; Pdf: ComponentType<RevisionPdfProps> }) {
  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.revisions}
      </Text>
      <RowGroup>
        {quote.revisions.map((revision) => {
          const { revision_no, payable_hellers, currency, pdf_revision_id } = revision;
          const note = revisionNote(revision, quote.revision_no, year);

          return (
            <View key={revision_no}>
              <ListRow
                title={texts.revision(revision_no)}
                {...(note === undefined ? {} : { subtitle: note })}
                {...(payable_hellers === null ? {} : { trailing: { kind: 'value', text: amountOf(payable_hellers, currency) } })}
              />
              {pdf_revision_id === null ? null : (
                <View style={styles.pdf}>
                  <Pdf key={pdf_revision_id} revision={pdf_revision_id} title={texts.revision(revision_no)} />
                </View>
              )}
            </View>
          );
        })}
      </RowGroup>
      {quote.has_unsent_changes ? <Text style={styles.note}>{texts.unsent}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.m },
  pdf: { paddingHorizontal: spacing.l, paddingBottom: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
