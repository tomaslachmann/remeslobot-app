import type { ReactNode } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors } from './theme';

type Props = { title: string; subtitle?: string; error?: string | null; children?: ReactNode; actions?: ReactNode };

/**
 * Rozvržení obrazovky: obsah nahoře se dá posouvat (velké systémové písmo nic nezkrátí),
 * akce jsou dole na dosah palce. Čtečka čte v pořadí nadpis, obsah, chyba, akce.
 */
export function Screen({ title, subtitle, error, children, actions }: Props) {
  return (
    <SafeAreaView edges={['top', 'bottom', 'left', 'right']} style={styles.safe}>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <Text accessibilityRole="header" style={styles.title}>
            {title}
          </Text>
          {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
          {children}
          {error ? (
            <Text accessibilityLiveRegion="polite" accessibilityRole="alert" style={styles.error}>
              {error}
            </Text>
          ) : null}
        </ScrollView>
        {actions ? <View style={styles.actions}>{actions}</View> : null}
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.surface },
  fill: { flex: 1 },
  content: { padding: 24, gap: 18 },
  title: { fontSize: 30, fontWeight: '800', color: colors.text },
  subtitle: { fontSize: 16, lineHeight: 22, color: colors.text },
  error: { fontSize: 16, color: colors.error },
  actions: { paddingHorizontal: 24, paddingBottom: 12, paddingTop: 8, gap: 10 },
});
