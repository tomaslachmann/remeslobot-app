import { StyleSheet, Text, View } from 'react-native';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { Segment } from '@/ui/controls/segment/Segment';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { colors, spacing, typography } from '@/ui/theme';
import type { AgreementCrossing } from './agreementCard';

type Props = { readonly crossing: AgreementCrossing; readonly disabled: boolean; readonly onDecide: (decision: 'act' | 'ask') => void };

const texts = proposalTexts.approval.crossing;

/** Otázka na jeden střet dvou dohod a odpověď na ni (#2538). Čtečka otázku přečte jednou, u skupiny voleb. */
export function CrossingQuestion({ crossing: { question, decision }, disabled, onDecide }: Props) {
  const assistant = useAssistant();

  return (
    <View style={styles.question}>
      <Text style={styles.text} accessibilityElementsHidden importantForAccessibility="no">
        {question}
      </Text>
      <Segment
        label={question}
        options={[
          { value: 'act', label: texts.act(assistant) },
          { value: 'ask', label: texts.ask },
        ]}
        value={decision}
        disabled={disabled}
        onChange={onDecide}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  question: { gap: spacing.s, paddingHorizontal: spacing.l, paddingVertical: spacing.m },
  text: { ...typography.callout, color: colors.text.ink },
});
