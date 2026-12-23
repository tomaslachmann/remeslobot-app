import { StyleSheet, Text, View } from 'react-native';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, spacing, typography } from '@/ui/theme';
import { HeaderPill, type HeaderPillAction } from '@/ui/headers/pill/HeaderPill';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  /** Pilulka Báry vlevo: její jméno na pilulce a kam se ťuknutím vrátíš pro čtečku. */
  back: Omit<HeaderPillAction, 'kind'>;
  /** Člověk místnosti s ID z API (barva avataru), jménem a iniciálou z API. */
  person: { personId: string; name: string; initial: string };
  /** Jedna řádka pod jménem („Místnost · zúženo na Podlaha 2026“). */
  context: string;
};

/**
 * Hlavička místnosti se zákazníkem (17a): pilulka Báry, avatar 40 s papírovým prstencem, jméno
 * a řádka o tom, co místnost ukazuje. Stojí nad podkladem v barvě člověka, vlastní pozadí nemá.
 * Jméno čtečka ohlásí jako nadpis i s řádkou pod ním; písmo má strop (`CHROME_MAX_FONT_SCALE`),
 * ať hlavička nezakryje zprávy, a řádka se zalomí, nic se neořízne.
 */
export function RoomHeader({ back, person, context }: Props) {
  return (
    <View style={styles.header}>
      <HeaderPill kind="bara" {...back} />
      {/* Jméno přečte nadpis vedle, avatar by ho čtečce řekl podruhé. */}
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Avatar kind="person" personId={person.personId} name={person.name} initials={person.initial} size="small" ring="paper" />
      </View>
      <View accessible accessibilityRole="header" accessibilityLabel={`${person.name}, ${context}`} style={styles.names}>
        <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.name}>{person.name}</Text>
        <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.context}>{context}</Text>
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
