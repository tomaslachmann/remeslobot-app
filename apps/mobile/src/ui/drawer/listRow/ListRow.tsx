import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Button } from '@/ui/controls/button/Button';
import { colors, minimumTouchTarget, spacing, typography } from '@/ui/theme';
import { renderTrailing, spokenTrailing, type RowTrailing } from './trailing/trailingKinds';

type Props = {
  /** Avatar člověka nebo dlaždice kategorie; jméno a název nese `title`, čtečka ji přeskočí. Bez něj text začíná u okraje. */
  leading?: ReactNode;
  title: string;
  /** Co místo názvu řekne čtečka, když se napsaný nedá přečíst. */
  spoken?: string;
  /** Druhá řádka („Dejvice · Podlaha 2026“). */
  subtitle?: string;
  /** Obsah vpravo z registru (hodnota, odznak, částka se stavem). Bez něj má řádek s ťuknutím šipku. */
  trailing?: RowTrailing;
  /** Akce vpravo jako outline tlačítko S („Připojit“); samostatný prvek pro čtečku. */
  action?: { readonly label: string; readonly accessibilityLabel?: string; readonly onPress: () => void };
  /** Ťuknutí na celý řádek (detail člověka, dokladu). */
  onPress?: () => void;
  /** Podržení řádku (celý náhled dokladu v kartě); jen zkratka, totéž musí jít i viditelným tlačítkem. */
  onLongPress?: () => void;
  /** Řádek je neaktivní (běží akce): ťuknutí nic neudělá a čtečka řekne, že je nedostupný. */
  disabled?: boolean;
  /** Řádek je zvolený (výběr z nabídky): čtečka to řekne, vzhled si řeší volající (`trailing`). */
  selected?: boolean;
  /** Co ťuknutí udělá, když to z názvu není jasné („Otevře adresu v mapě“); čtečka to řekne po popisku. */
  hint?: string;
};

const chevron: RowTrailing = { kind: 'chevron' };

/**
 * Řádek seznamu (návrh „Řádek seznamu a dlaždice“): vlevo avatar nebo dlaždice kategorie, dvě
 * řádky textu, vpravo hodnota, odznak nebo šipka. Jeden řádek pro zákazníky, doklady, termíny
 * i přístupy. Čtečka čte řádek jako celek v pořadí, jak ho vidí oko; akce vpravo je zvlášť.
 */
export function ListRow({ leading, title, spoken, subtitle, trailing, action, onPress, onLongPress, disabled, selected, hint }: Props) {
  // Při velkém písmu je vedle obsahu vpravo název tak úzký, že se láme po písmenech: obsah vpravo jde pod text.
  const stacked = useLargeText();
  const end = trailing ?? (onPress ? chevron : undefined);
  const label = [spoken ?? title, subtitle, end ? spokenTrailing(end) : null].filter(Boolean).join(', ');

  return (
    <View style={styles.row}>
      <Pressable
        accessible
        accessibilityRole={onPress ? 'button' : undefined}
        accessibilityLabel={label}
        accessibilityHint={hint}
        onPress={onPress}
        onLongPress={onLongPress}
        disabled={disabled}
        accessibilityState={disabled || selected ? { ...(disabled ? { disabled: true } : {}), ...(selected ? { selected: true } : {}) } : undefined}
        style={[styles.content, stacked && styles.contentStacked]}
      >
        {leading ? (
          <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            {leading}
          </View>
        ) : null}
        <View style={[styles.texts, stacked && styles.textsStacked]}>
          <Text style={styles.title}>{title}</Text>
          {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
        </View>
        {end ? <View style={[styles.trailing, stacked && styles.trailingStacked]}>{renderTrailing(end)}</View> : null}
      </Pressable>
      {action ? <Button label={action.label} accessibilityLabel={action.accessibilityLabel} variant="outline" size="S" onPress={action.onPress} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l },
  content: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m },
  contentStacked: { flexDirection: 'column', alignItems: 'flex-start', gap: spacing.xs },
  texts: { flex: 1, minWidth: 0 },
  textsStacked: { flex: 0, alignSelf: 'stretch' },
  /** S velkým písmem dostane obsah vpravo nejvýš necelou polovinu, název se nezmáčkne. */
  trailing: { flexShrink: 1, maxWidth: '45%', alignItems: 'flex-end' },
  trailingStacked: { maxWidth: '100%', alignItems: 'flex-start' },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  subtitle: { ...typography.footnote, color: colors.text.gray },
});
