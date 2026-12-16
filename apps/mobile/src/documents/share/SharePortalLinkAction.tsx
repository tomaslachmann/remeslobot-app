import { StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { sharePortalLinkTexts } from './sharePortalLinkTexts';

type Props = { onShare: () => void; busy: boolean; disabled?: boolean; failure: string | null };

/**
 * Tlačítko „Sdílet odkaz“ a chyba pod ním (#2038). Během vydávání tlačítko pracuje a druhé ťuknutí nic nepošle.
 * Chyba má barvu chyby a čtečka ji přečte, jakmile se objeví.
 */
export function SharePortalLinkAction({ onShare, busy, disabled = busy, failure }: Props) {
  useAnnouncement(failure ?? undefined);

  return (
    <View style={styles.action}>
      <Button label={sharePortalLinkTexts.share} icon="openOutside" variant="secondary" busy={busy} disabled={disabled} accessibilityHint={sharePortalLinkTexts.shareHint} onPress={onShare} />
      {failure === null ? null : <Text style={styles.failed}>{failure}</Text>}
    </View>
  );
}

const styles = StyleSheet.create({
  action: { gap: spacing.s },
  failed: { ...typography.callout, ...textColorStyle(colors.status.irreversible.foreground) },
});
