import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Button } from '@/ui/controls/button/Button';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import type { DetailAction } from '@/ui/headers/detail/DetailHeader';
import { Icon } from '@/ui/icon/Icon';
import { SheetSurface } from '@/ui/sheet/SheetSurface';
import { Badge } from '@/ui/status/badge/Badge';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { colors, spacing, typography, widgetSizes } from '@/ui/theme';
import { calendarDetailTexts } from './calendarDetailTexts';

/** Řádek detailu: ikona nebo avatar vlevo, hlavní text a pod ním popisek; čtečka čte `spoken`, když se napsaný nedá přečíst. */
export type DetailLine = { readonly key: string; readonly leading?: ReactNode; readonly title: string; readonly subtitle?: string; readonly spoken?: string };

/** Kdy to je: text pro oko a stejné slovy pro čtečku („út 3. 11. · 9:00–10:00“, „úterý 3. listopadu od 9:00 do 10:00“). */
export type DetailWhen = { readonly text: string; readonly spoken: string };

/**
 * Co detail ukáže, ať je to termín, nebo volné okno (návrh 7f): nadpis, štítek stavu, kdy to je, řádky s ikonou,
 * jedno nebo dvě tlačítka a pod čarou věta, co se dá říct Báře. Tlačítko, které termín nemá čím splnit (bez
 * adresy nebo čísla), v `actions` prostě chybí.
 */
export type DetailContent = {
  readonly title: string;
  readonly badge: { readonly kind: BadgeKindName; readonly text: string } | null;
  readonly when: readonly DetailWhen[];
  readonly lines: readonly DetailLine[];
  readonly actions: readonly DetailAction[];
  readonly say: string | null;
  /** Proč poslední akce neprošla (věta ze serveru nebo o výpadku sítě). */
  readonly failure?: string | null;
};

type Props = {
  /** Nadpis, dokud se detail načítá nebo se nenačetl. */
  fallbackTitle: string;
  /** Čtení detailu; ukáže načítání, chybu a „Zkusit znovu“. */
  read: DrawerRead<unknown>;
  /** Obsah z načtených dat, `null`, dokud žádná nejsou. */
  content: DetailContent | null;
  onClose: () => void;
};

/**
 * Karta detailu po klepnutí na kalendář (#606, návrh 7f): spodní list přes rozhovor, zavře se křížkem nebo
 * klepnutím mimo. Společný pro termín i volné okno, obsah dodá modul druhu. Při velkém písmu jdou tlačítka
 * pod sebe a texty se lámou po slovech.
 */
export function DetailSheet({ fallbackTitle, read, content, onClose }: Props) {
  const large = useLargeText();
  useAnnouncement(content?.failure);

  return (
    <SheetSurface title={content?.title ?? fallbackTitle} onClose={onClose}>
      <ReadStatus loaded={content !== null} loading={read.loading} failure={read.failure} retry={read.retry} retryable={read.retryable ?? true} loadingLabel={calendarDetailTexts.loading} />
      {content === null ? null : (
        <>
          {content.badge === null ? null : <Badge kind={content.badge.kind} text={content.badge.text} />}
          <View style={styles.when}>
            {content.when.map(({ text, spoken }, index) => (
              <Text key={`${index}:${text}`} accessibilityLabel={spoken} style={styles.whenText}>
                {text}
              </Text>
            ))}
          </View>
          {content.lines.length === 0 ? null : (
            <RowGroup>
              {content.lines.map(({ key, leading, title, subtitle, spoken }) => (
                <ListRow key={key} {...(leading === undefined ? {} : { leading })} title={title} {...(subtitle === undefined ? {} : { subtitle })} {...(spoken === undefined ? {} : { spoken })} />
              ))}
            </RowGroup>
          )}
          {content.failure ? <Text style={styles.failure}>{content.failure}</Text> : null}
          {content.actions.length === 0 ? null : (
            <View style={[styles.actions, large && styles.actionsStacked]}>
              {content.actions.map(({ label, icon, onPress, hint, busy = false }) => (
                <View key={label} style={large ? undefined : styles.action}>
                  <Button variant="outline" label={label} icon={icon} onPress={onPress} busy={busy} accessibilityHint={hint} />
                </View>
              ))}
            </View>
          )}
          {content.say === null ? null : (
            <View style={styles.say}>
              <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
                <Icon name="microphone" size={widgetSizes.headerIconSize} tint={colors.text.gray} />
              </View>
              <Text style={styles.sayText}>{content.say}</Text>
            </View>
          )}
        </>
      )}
    </SheetSurface>
  );
}

const styles = StyleSheet.create({
  when: { gap: spacing.xxxs },
  whenText: { ...typography.calloutStrong, color: colors.text.ink },
  failure: { ...typography.footnote, color: colors.text.ink },
  actions: { flexDirection: 'row', gap: spacing.s },
  actionsStacked: { flexDirection: 'column' },
  action: { flex: 1 },
  say: { flexDirection: 'row', alignItems: 'center', gap: spacing.s, paddingTop: spacing.ml, borderTopWidth: 1, borderTopColor: colors.line.divider },
  sayText: { ...typography.footnote, flex: 1, color: colors.text.gray },
});
