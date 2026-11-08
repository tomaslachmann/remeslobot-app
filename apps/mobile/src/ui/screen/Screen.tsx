import { HeaderHeightContext } from 'expo-router/react-navigation';
import { use, type ReactNode } from 'react';
import { Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { screenHeadings, type ScreenHeadingName } from './screenHeadings';
import { ScreenKeyboardAvoidingView } from './ScreenKeyboardAvoidingView';

type Props = {
  title?: string;
  subtitle?: string;
  heading?: ScreenHeadingName;
  error?: string | null;
  children?: ReactNode;
  actions?: ReactNode;
};

/**
 * Rozvržení obrazovky: obsah nahoře se dá posouvat (velké systémové písmo nic nezkrátí),
 * akce jsou dole na dosah palce. Čtečka čte v pořadí nadpis, obsah, chyba, akce; novou chybu
 * ohlásí `useAnnouncement` (text chyby proto není živá oblast, nezazní dvakrát). Bez nadpisu
 * je obrazovka, jejíž obsah má nadpis sám (dokument v Markdownu). Velikost nadpisu dává
 * `heading` z registru `screenHeadings` (výchozí krok registrace, 14a).
 * Hlavička vnořených obrazovek je průhledná (`backOnlyHeader`), obsah proto začíná pod její
 * výškou, bez hlavičky pod stavovým řádkem.
 */
export function Screen({ title, subtitle, heading = 'step', error, children, actions }: Props) {
  const headerHeight = use(HeaderHeightContext) ?? 0;
  const { top } = useSafeAreaInsets();
  const look = screenHeadings[heading];
  useAnnouncement(error);

  return (
    <SafeAreaView edges={['bottom', 'left', 'right']} style={[styles.safe, { paddingTop: Math.max(headerHeight, top) }]}>
      <ScreenKeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
        <ScrollView contentContainerStyle={[styles.content, look.content]} keyboardShouldPersistTaps="handled">
          {title || subtitle ? (
            <View style={styles.heading}>
              {title ? (
                <Text accessibilityRole="header" style={[look.title, styles.title]}>
                  {title}
                </Text>
              ) : null}
              {subtitle ? <Text style={[look.subtitle, styles.subtitle]}>{subtitle}</Text> : null}
            </View>
          ) : null}
          {children}
          {error ? <Text style={styles.error}>{error}</Text> : null}
        </ScrollView>
        {actions ? <View style={styles.actions}>{actions}</View> : null}
      </ScreenKeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  content: { padding: spacing.screen, gap: spacing.xl },
  heading: { gap: spacing.s },
  title: { color: colors.text.ink },
  subtitle: { color: colors.text.inkSoft },
  error: { ...typography.callout, ...textColorStyle(colors.status.irreversible.foreground) },
  actions: { paddingHorizontal: spacing.screen, paddingBottom: spacing.m, paddingTop: spacing.s, gap: spacing.sm },
});
