import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '@/ui/theme';
import { HeaderPill, type HeaderPillAction } from '@/ui/headers/pill/HeaderPill';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  /** Co stojí nad nadpisem (odznak stavu s datem v detailu zakázky, návrh 25b); čtečka to přečte před nadpisem. */
  above?: ReactNode;
  title: string;
  /** Jedna věta, co tu najdeš („62 faktur a nabídek od března.“); přihrádka (návrh 11) ji nemá. */
  lead?: string;
  /** Pilulka Zpět s názvem stránky, kam se vracíš („Zpět k Báře“); skládá ho volající. */
  back: Omit<HeaderPillAction, 'kind'>;
};

/**
 * Hlavička stránky Šuplíku (návrh „Hlavička stránky“): pilulka Zpět, nadpis 34 a nejvýš jedna věta;
 * nad nadpisem může stát stav záznamu (návrh 25b).
 * Nadpis čtečka ohlásí jako nadpis.
 */
export function PageHeader({ above, title, lead, back }: Props) {
  return (
    <View style={styles.header}>
      <HeaderPill kind="back" {...back} />
      <View style={styles.titles}>
        {above}
        <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} accessibilityRole="header" style={styles.title}>
          {title}
        </Text>
        {lead === undefined ? null : <Text style={styles.lead}>{lead}</Text>}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { gap: spacing.m, alignItems: 'flex-start' },
  titles: { gap: spacing.xxs },
  title: { ...typography.pageTitle, color: colors.text.ink },
  lead: { ...typography.remark, color: colors.text.gray },
});
