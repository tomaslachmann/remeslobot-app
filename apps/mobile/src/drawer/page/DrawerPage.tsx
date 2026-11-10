import type { ReactNode } from 'react';
import { Platform, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { colors, spacing } from '@/ui/theme';

type Props = {
  /** Obsah stránky od hlavičky dolů; posouvá se. */
  children: ReactNode;
  /** Co drží dole na palec (lišta hledání, hlavní akce); nic, když stránka dole nic nemá. */
  bar?: ReactNode;
};

/**
 * Rám stránky šuplíku (celý šuplík, přihrádka, detail, výsledek hledání): papír, bezpečné okraje,
 * posuvný obsah a pruh dole. Do lišty hledání v pruhu se píše, proto rám uhýbá klávesnici (#849).
 */
export function DrawerPage({ children, bar }: Props) {
  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScreenKeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
          <ScrollView style={styles.fill} contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
            {children}
          </ScrollView>
          {bar === undefined ? null : <View style={styles.bar}>{bar}</View>}
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  content: { paddingTop: spacing.xxs, paddingHorizontal: spacing.l, paddingBottom: spacing.l, gap: spacing.m },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
