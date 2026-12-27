import { Image, StyleSheet, Text, View } from 'react-native';
import type { PhonePhoto } from '@/photos/PhonePhotos';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { barSizes, colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { photoTexts } from './photoTexts';

const texts = photoTexts.attached;

type Props = {
  readonly photo: PhonePhoto;
  /** Fotka právě odchází: odebrat ji už nejde. */
  readonly sending: boolean;
  /** Řemeslník chtěl odpovědět na kartu; s přiloženou fotkou to nejde. */
  readonly beforeCard: boolean;
  readonly onRemove: () => void;
};

/** Nad lištou, když je přiložená fotka (29j): náhled, co s ní jde dělat, a křížek. Čtečka větu ohlásí, jakmile se objeví nebo změní. */
export function AttachedPhoto({ photo, sending, beforeCard, onRemove }: Props) {
  const idle = beforeCard ? texts.beforeCard : texts.ready;
  const message = sending ? texts.sending : idle;
  useAnnouncement(message);

  return (
    <View style={styles.strip}>
      <Image source={{ uri: photo.uri }} style={styles.preview} accessible={false} />
      <Text style={styles.message}>{message}</Text>
      <IconButton kind="close" accessibilityLabel={texts.remove} onPress={onRemove} disabled={sending} />
    </View>
  );
}

const styles = StyleSheet.create({
  strip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingVertical: spacing.s,
    paddingHorizontal: spacing.s,
    borderRadius: radii.field,
    backgroundColor: colors.fill.surface,
  },
  preview: { width: barSizes.photoPreview, height: barSizes.photoPreview, borderRadius: radii.field },
  message: { ...typography.footnote, flex: 1, ...textColorStyle(colors.text.ink) },
});
