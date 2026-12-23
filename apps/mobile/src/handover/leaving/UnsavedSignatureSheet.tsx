import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { handoverTexts } from '../handoverTexts';
import type { UnsavedSignature } from './useUnsavedSignature';

const texts = handoverTexts.unsaved;

/** List s otázkou, jestli odejít bez uložení (#280); zavření listu znamená zůstat. */
export function UnsavedSignatureSheet({ asking, stay, leave }: UnsavedSignature) {
  return (
    <BottomSheet visible={asking} title={texts.title} onClose={stay}>
      <View style={styles.body}>
        <Text style={styles.lead}>{texts.lead}</Text>
        <View style={styles.actions}>
          <Button label={texts.stay} onPress={stay} />
          <Button label={texts.leave} variant="secondary" onPress={leave} />
        </View>
      </View>
    </BottomSheet>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  lead: { ...typography.callout, ...textColorStyle(colors.text.ink) },
  actions: { gap: spacing.s },
});
