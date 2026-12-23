import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import type { IconName } from '@/ui/icon/icons';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, detailHeaderSizes, spacing, typography } from '@/ui/theme';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

/** Akce v hlavičce detailu („Zavolat“, „Do místnosti“). */
export type DetailAction = { label: string; icon: IconName; onPress: () => void; disabled?: boolean; busy?: boolean; hint?: string };

type Props = {
  /** Člověk s ID z API (barva avataru), celým jménem a iniciálami. */
  person: { personId: string; name: string; initials: string };
  /** Jedna řádka kontextu („Na Ořechovce 14 · od 2024“); bez ní hlavička řádku nemá. */
  context?: string | undefined;
  /** Nejvýš dvě secondary akce vedle sebe; akce, kterou člověk zrovna nemá (místnost, dokud nenapsal), chybí. */
  actions: readonly DetailAction[];
};

/**
 * Hlavička detailu (návrh „Hlavička detailu“): velký avatar, jméno, jedna řádka kontextu
 * a nejvýš dvě secondary akce v poměru šířek 1 : 1.4 jako v návrhu. Avatar je z #424 (velký 96, rozhodnutí zakladatele k #424), tlačítka
 * z #423. Jméno čtečka ohlásí jako nadpis.
 */
export function DetailHeader({ person, context, actions }: Props) {
  return (
    <View style={styles.header}>
      <View style={styles.identity}>
        <Avatar kind="person" personId={person.personId} name={person.name} initials={person.initials} size="large" />
        <View style={styles.names}>
          <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} accessibilityRole="header" style={styles.name}>
            {person.name}
          </Text>
          {context === undefined ? null : <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.context}>{context}</Text>}
        </View>
      </View>
      {actions.length === 0 ? null : (
        <View style={styles.actions}>
          {actions.map((action, index) => (
            <View key={action.label} style={[styles.action, { flexGrow: detailHeaderSizes.actionShares[index] ?? 1 }]}>
              <Button variant="secondary" label={action.label} icon={action.icon} onPress={action.onPress} disabled={action.disabled ?? false} busy={action.busy ?? false} accessibilityHint={action.hint} />
            </View>
          ))}
        </View>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  header: { gap: spacing.ml },
  identity: { flexDirection: 'row', alignItems: 'center', gap: spacing.l },
  names: { flex: 1, gap: spacing.xxxs },
  name: { ...typography.heading, color: colors.text.ink },
  context: { ...typography.footnote, color: colors.text.gray },
  actions: { flexDirection: 'row', gap: spacing.s },
  action: { flexBasis: 0 },
});
