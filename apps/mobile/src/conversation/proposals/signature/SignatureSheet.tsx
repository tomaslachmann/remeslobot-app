import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { Widget } from '@/ui/conversation/widget/Widget';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { faceOf } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { ReaderGender } from '@/session/useReaderGender';

const texts = proposalTexts.signature;

type Props = {
  /** Návrh, který se podepisuje; `null` = list je zavřený. */
  readonly proposal: OpenProposal | null;
  readonly reader: ReaderGender;
  readonly onConfirm: () => void;
  readonly onClose: () => void;
};

/**
 * Potvrzovací list před podpisem (#1784, research 04 §2b): věta Báry a obsah karty přesně jako
 * v rozhovoru (modul druhu návrhu, {@link faceOf}), pod nimi jediné „Podepsat a schválit“. Nic se tu
 * neskládá ani nepočítá: částku ukáže karta, která ji nese (TODO(#1507): karta faktury). Zavření
 * nic neodešle.
 */
export function SignatureSheet({ proposal, reader, onConfirm, onClose }: Props) {
  const face = proposal && faceOf(proposal, reader);

  return (
    <BottomSheet visible={face !== null} title={texts.title} onClose={onClose}>
      {face ? (
        <View style={styles.content}>
          {face.sentence ? <Text style={styles.sentence}>{face.sentence}</Text> : null}
          {face.widget ? <Widget {...face.widget} arriving={false} /> : null}
          <Text style={styles.explain}>{texts.explain}</Text>
          <Button variant="primary" size="L" label={texts.confirm} onPress={onConfirm} />
        </View>
      ) : null}
    </BottomSheet>
  );
}

const styles = StyleSheet.create({
  content: { gap: spacing.m },
  sentence: { ...typography.body, ...textColorStyle(colors.text.ink) },
  explain: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
});
