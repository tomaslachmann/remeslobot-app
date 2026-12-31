import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Button } from '@/ui/controls/button/Button';
import { CheckboxBox } from '@/ui/controls/checkbox/CheckboxBox';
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
  /** Řádek je zaškrtávátko: čtvereček vlevo a čtečka řekne, jestli je zaškrtnutý; ťuknutí ho přepíná. */
  checked?: boolean;
  /** Řádek rozbaluje, co je pod ním: čtečka řekne, jestli je rozbalený. */
  expanded?: boolean;
  /** Co ťuknutí udělá, když to z názvu není jasné („Otevře adresu v mapě“); čtečka to řekne po popisku. */
  hint?: string;
};

const chevron: RowTrailing = { kind: 'chevron' };

/**
 * Řádek seznamu (návrh „Řádek seznamu a dlaždice“): vlevo avatar nebo dlaždice kategorie, dvě
 * řádky textu, vpravo hodnota, odznak nebo šipka. Jeden řádek pro zákazníky, doklady, termíny
 * i přístupy. Čtečka čte řádek jako celek v pořadí, jak ho vidí oko; akce vpravo je zvlášť.
 */
export function ListRow({ leading, title, spoken, subtitle, trailing, action, onPress, onLongPress, disabled, selected, checked, expanded, hint }: Props) {
  const large = useLargeText();
  const end = trailing ?? (onPress && checked === undefined ? chevron : undefined);
  const spokenEnd = end ? spokenTrailing(end) : null;
  // Při velkém písmu je vedle textu vpravo název tak úzký, že se láme po písmenech: text nebo akce vpravo jdou pod text.
  // Avatar vlevo a samotná šipka (ozdoba bez textu) zůstávají vedle textu jako při běžném písmu.
  const trailingBelow = large && spokenEnd !== null;
  const actionBelow = large && action !== undefined;
  const label = [spoken ?? title, subtitle, spokenEnd].filter(Boolean).join(', ');

  return (
    <View style={[styles.row, actionBelow && styles.rowStacked]}>
      <Pressable
        accessible
        accessibilityRole={checked !== undefined ? 'checkbox' : onPress ? 'button' : undefined}
        accessibilityLabel={label}
        accessibilityHint={hint}
        onPress={onPress}
        onLongPress={onLongPress}
        disabled={disabled}
        accessibilityState={disabled || selected || checked !== undefined || expanded !== undefined ? { ...(checked === undefined ? {} : { checked }), ...(disabled ? { disabled: true } : {}), ...(selected ? { selected: true } : {}), ...(expanded === undefined ? {} : { expanded }) } : undefined}
        style={[styles.content, actionBelow && styles.contentFull]}
      >
        {checked === undefined ? null : <CheckboxBox checked={checked} />}
        {leading ? (
          <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            {leading}
          </View>
        ) : null}
        <View style={styles.texts}>
          <Text style={styles.title}>{title}</Text>
          {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
          {end && trailingBelow ? <View style={styles.trailingBelow}>{renderTrailing(end)}</View> : null}
        </View>
        {end && !trailingBelow ? <View style={styles.trailing}>{renderTrailing(end)}</View> : null}
      </Pressable>
      {action ? <Button label={action.label} accessibilityLabel={action.accessibilityLabel} variant="outline" size="S" onPress={action.onPress} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l },
  content: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m },
  contentFull: { flex: 0, alignSelf: 'stretch' },
  rowStacked: { flexDirection: 'column', alignItems: 'flex-start', gap: 0 },
  texts: { flex: 1, minWidth: 0 },
  /** S velkým písmem dostane obsah vpravo nejvýš necelou polovinu, název se nezmáčkne. */
  trailing: { flexShrink: 1, maxWidth: '45%', alignItems: 'flex-end' },
  trailingBelow: { alignItems: 'flex-start', marginTop: spacing.xs },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  subtitle: { ...typography.footnote, color: colors.text.gray },
});
