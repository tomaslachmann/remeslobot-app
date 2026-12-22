import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import type { DrawerRead } from '@/drawer/source/useDrawerRead';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Button } from '@/ui/controls/button/Button';
import type { ButtonVariantName } from '@/ui/controls/button/buttonVariants';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import type { DetailAction } from '@/ui/headers/detail/DetailHeader';
import { Icon } from '@/ui/icon/Icon';
import { forAssistant, useAssistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { SheetSurface } from '@/ui/sheet/SheetSurface';
import { Badge } from '@/ui/status/badge/Badge';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography, widgetSizes } from '@/ui/theme';
import { calendarDetailTexts } from './calendarDetailTexts';

/**
 * Řádek detailu: ikona nebo avatar vlevo, hlavní text a pod ním popisek; čtečka čte `spoken`, když se napsaný nedá přečíst.
 * Text o parťákovi („Navrhla Bára“) nese jeho jméno a rod z API (#457).
 */
export type DetailLine = { readonly key: string; readonly leading?: ReactNode; readonly title: string | ByAssistant; readonly subtitle?: string; readonly spoken?: string };

/** Kdy to je: text pro oko a stejné slovy pro čtečku („út 3. 11. · 9:00–10:00“, „úterý 3. listopadu od 9:00 do 10:00“). */
export type DetailWhen = { readonly text: string; readonly spoken: string };

/** Tlačítko, které v detailu něco změní nebo odešle („Potvrdit termín“); varianta říká, jestli je hlavní. */
export type DetailDecision = DetailAction & { readonly variant: ButtonVariantName };

/** Věta pod rozhodnutím: `warning`, proč neprošlo nebo není vidět, `info`, že je předané a pokračuje jinde. */
export type DetailNotice = { readonly kind: 'warning' | 'info'; readonly message: string };

/**
 * Co detail ukáže, ať je to termín, nebo volné okno (návrh 7f): nadpis, štítek stavu, kdy to je, řádky s ikonou,
 * jedno nebo dvě tlačítka a pod čarou věta, co se dá říct Báře. Tlačítko, které termín nemá čím splnit (bez
 * adresy nebo čísla), v `actions` prostě chybí. Rozhodnutí (`decisions`) stojí nad nimi a pod nimi věty, jak
 * dopadla (`notices`): každý úkon má svou, jedna druhou neschová.
 */
export type DetailContent = {
  readonly title: string;
  readonly badge: { readonly kind: BadgeKindName; readonly text: string } | null;
  readonly when: readonly DetailWhen[];
  readonly lines: readonly DetailLine[];
  readonly decisions?: readonly DetailDecision[];
  /** Rozhodnutí pod sebou na celou šířku: delší popisky by se vedle sebe lámaly na dva řádky. */
  readonly stackedDecisions?: boolean;
  readonly notices?: readonly DetailNotice[];
  readonly actions: readonly DetailAction[];
  /** Věta o parťákovi nese jeho jméno ve tvaru z API (#457). */
  readonly say: string | ByAssistant | null;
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

/** Tlačítka vedle sebe; při velkém písmu nebo na přání obsahu (`stacked`) pod sebou na celou šířku; bez tlačítek nic. */
function ButtonRow({ buttons, stacked = false }: { buttons: readonly (DetailAction & { readonly variant?: ButtonVariantName })[]; stacked?: boolean }) {
  const largeText = useLargeText();
  const large = largeText || stacked;

  return buttons.length === 0 ? null : (
    <View style={[styles.actions, large && styles.actionsStacked]}>
      {buttons.map(({ label, icon, onPress, hint, variant = 'outline', busy = false, disabled = false }) => (
        <View key={label} style={large ? undefined : styles.action}>
          <Button variant={variant} label={label} icon={icon} onPress={onPress} busy={busy} disabled={disabled} accessibilityHint={hint} />
        </View>
      ))}
    </View>
  );
}

/**
 * Karta detailu po klepnutí na kalendář (#606, návrh 7f): spodní list přes rozhovor, zavře se křížkem nebo
 * klepnutím mimo. Společný pro termín i volné okno, obsah dodá modul druhu. Při velkém písmu jdou tlačítka
 * pod sebe a texty se lámou po slovech.
 */
export function DetailSheet({ fallbackTitle, read, content, onClose }: Props) {
  const assistant = useAssistant();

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
                <ListRow key={key} {...(leading === undefined ? {} : { leading })} title={forAssistant(title, assistant)} {...(subtitle === undefined ? {} : { subtitle })} {...(spoken === undefined ? {} : { spoken })} />
              ))}
            </RowGroup>
          )}
          <ButtonRow buttons={content.decisions ?? []} stacked={content.stackedDecisions ?? false} />
          {(content.notices ?? []).map(({ kind, message }) => (
            <InfoStrip key={`${kind}:${message}`} kind={kind} message={message} />
          ))}
          <ButtonRow buttons={content.actions} />
          {content.say === null ? null : (
            <View style={styles.say}>
              <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
                <Icon name="microphone" size={widgetSizes.headerIconSize} tint={colors.text.gray} />
              </View>
              <Text style={styles.sayText}>{forAssistant(content.say, assistant)}</Text>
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
  actions: { flexDirection: 'row', gap: spacing.s },
  actionsStacked: { flexDirection: 'column' },
  action: { flex: 1 },
  say: { flexDirection: 'row', alignItems: 'center', gap: spacing.s, paddingTop: spacing.ml, borderTopWidth: 1, borderTopColor: colors.line.divider },
  sayText: { ...typography.footnote, flex: 1, color: colors.text.gray },
});
