import { StyleSheet, Text, View } from 'react-native';
import { Button } from '../../controls/button/Button';
import type { IconName } from '../../icon/icons';
import { Avatar } from '../../identity/avatar/Avatar';
import { colors, detailHeaderSizes, spacing, typography } from '../../theme';

/** Akce v hlavičce detailu („Zavolat“, „Do místnosti“). */
export type DetailAction = { label: string; icon: IconName; onPress: () => void };

type Props = {
  /** Člověk s ID z API (barva avataru), celým jménem a iniciálami. */
  person: { personId: string; name: string; initials: string };
  /** Jedna řádka kontextu („Na Ořechovce 14 · od 2024“). */
  context: string;
  /** Dvě secondary akce vedle sebe. */
  actions: readonly [DetailAction, DetailAction];
};

/**
 * Hlavička detailu (návrh „Hlavička detailu“): velký avatar, jméno, jedna řádka kontextu
 * a dvě secondary akce v poměru šířek 1 : 1.4 jako v návrhu. Avatar je z #424 (velký 96, rozhodnutí zakladatele k #424), tlačítka
 * z #423. Jméno čtečka ohlásí jako nadpis.
 */
export function DetailHeader({ person, context, actions }: Props) {
  return (
    <View style={styles.header}>
      <View style={styles.identity}>
        <Avatar kind="person" personId={person.personId} name={person.name} initials={person.initials} size="large" />
        <View style={styles.names}>
          <Text accessibilityRole="header" style={styles.name}>
            {person.name}
          </Text>
          <Text style={styles.context}>{context}</Text>
        </View>
      </View>
      <View style={styles.actions}>
        {actions.map((action, index) => (
          <View key={action.label} style={[styles.action, { flexGrow: detailHeaderSizes.actionShares[index] }]}>
            <Button variant="secondary" label={action.label} icon={action.icon} onPress={action.onPress} />
          </View>
        ))}
      </View>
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
