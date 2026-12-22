import { StyleSheet, Text, View } from 'react-native';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { colors, spacing, typography } from '@/ui/theme';
import { memoryOrigin } from '../../../../records/memories/memoryOrigin';
import type { AgreementsPart, AgreementsPartProps } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.learned;

/**
 * Co se naučila (#286, návrh 33a, 33b): první stránka paměti, kterou čtenář smí vidět, od nejnovější, každá
 * svou větou a pod ní odkud to Bára ví, stejně jako paměť v detailu člověka (`memoryOrigin`). Zapomíná se
 * větou Báře, proto pod seznamem „Řekni „tohle zapomeň“…“ a u položky „Změnit“.
 */
function LearnedBody({ agreements, onChange, now }: AgreementsPartProps) {
  const { items, next_cursor: nextCursor } = agreements.learned;
  const assistant = useAssistant();
  if (items.length === 0) return <EmptyState {...texts.empty(assistant)} />;

  return (
    <View style={styles.learned}>
      <RowGroup>
        {items.map((row) => (
          <ListRow key={row.address} title={row.title} subtitle={memoryOrigin(row, now)} action={{ label: agreementsTexts.change, onPress: onChange }} />
        ))}
      </RowGroup>
      <Text style={styles.note}>{texts.forget(assistant)}</Text>
      {nextCursor === null ? null : <Text style={styles.note}>{texts.olderOnRequest(items.length, assistant)}</Text>}
    </View>
  );
}

const styles = StyleSheet.create({
  learned: { gap: spacing.s },
  note: { ...typography.footnote, color: colors.text.gray },
});

export const learnedPart: AgreementsPart = { name: 'learned', title: texts.title, Body: LearnedBody };
