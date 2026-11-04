import { StyleSheet, Text, View } from 'react-native';
import { Avatar } from '../../identity/avatar/Avatar';
import { colors, spacing, typography } from '../../theme';
import { BaraPill } from './BaraPill';

type Props = {
  /** Pilulka Báry vlevo: kam se ťuknutím vrátíš. */
  back: { label: string; onPress: () => void };
  /** Člověk místnosti s ID z API (barva avataru), jménem a iniciálami. */
  person: { personId: string; name: string; initials: string };
  /** Jedna řádka pod jménem („Místnost · zúženo na Podlaha 2026“). */
  context: string;
};

/**
 * Hlavička místnosti se zákazníkem (17a): pilulka Báry, avatar 40, jméno a řádka o tom, co
 * místnost ukazuje. Stojí nad podkladem v barvě člověka, vlastní pozadí nemá. Jméno čtečka
 * ohlásí jako nadpis i s řádkou pod ním; při velkém písmu se řádka zalomí, nic se neořízne.
 */
export function RoomHeader({ back, person, context }: Props) {
  return (
    <View style={styles.header}>
      <BaraPill {...back} />
      {/* Jméno přečte nadpis vedle, avatar by ho čtečce řekl podruhé. */}
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Avatar kind="person" personId={person.personId} name={person.name} initials={person.initials} size="small" />
      </View>
      <View accessible accessibilityRole="header" accessibilityLabel={`${person.name}, ${context}`} style={styles.names}>
        <Text style={styles.name}>{person.name}</Text>
        <Text style={styles.context}>{context}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm, paddingTop: spacing.xxs, paddingBottom: spacing.s, paddingHorizontal: spacing.l },
  names: { flex: 1 },
  name: { ...typography.personName, color: colors.text.ink },
  context: { ...typography.note, color: colors.text.inkSoft },
});
