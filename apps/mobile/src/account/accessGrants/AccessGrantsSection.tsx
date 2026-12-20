import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { Switch } from '@/ui/controls/switch/Switch';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { accessTexts as texts } from './accessTexts';
import { accessRows, type AccessRow } from './kinds/accessKinds';
import { useAccessGrants, useAccessToggle, type AccessGrantsRead } from './useAccessGrants';

/**
 * Oddíl Přístupy v Účtu (#1636, UC-4): každý druh přístupu s vypínačem, větou, co Bára vidí a co ne, a po vypnutí
 * větou, co bez něj nejde. Vypínače jsou přímo v Účtu (rozhodnutí zakladatele 25. 11. 2026 v #82).
 */
export function AccessGrantsSection({ companyId }: { companyId: string }) {
  const { toggle, busy, error } = useAccessToggle(companyId);

  return <AccessGrantsView read={useAccessGrants(companyId)} busy={busy} error={error} onToggle={toggle} />;
}

type ViewProps = {
  readonly read: AccessGrantsRead;
  /** Změna přístupu běží: vypínače jsou neaktivní. */
  readonly busy: boolean;
  /** Proč se změna nepovedla (server, spojení). */
  readonly error: string | null;
  readonly onToggle: (row: AccessRow) => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, řádky přístupů a neúspěch změny. */
export function AccessGrantsView({ read: { grants, loading, failure, retry }, busy, error, onToggle }: ViewProps) {
  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <ReadStatus loaded={grants !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {error === null ? null : <InfoStrip kind="warning" message={error} />}
      {grants === null ? null : (
        <RowGroup>
          {accessRows(grants).map((row) => (
            <AccessRowView key={row.grant.kind} row={row} busy={busy} onToggle={onToggle} />
          ))}
        </RowGroup>
      )}
    </View>
  );
}

function AccessRowView({ row, busy, onToggle }: { row: AccessRow; busy: boolean; onToggle: (row: AccessRow) => void }) {
  const { grant, module, on } = row;
  const turn = on ? module.turnOff : module.turnOn;

  return (
    <View style={styles.row}>
      <Switch label={module.title} value={on} disabled={busy || turn === null} onToggle={() => onToggle(row)} />
      <Text style={styles.note}>{module.sees}</Text>
      <Text style={styles.note}>{module.hidden}</Text>
      {on ? null : <Text style={styles.note}>{module.without}</Text>}
      {turn === null ? <Text style={styles.note}>{texts.turnOnLater}</Text> : null}
      {grant.scope === 'company' ? <Text style={styles.note}>{texts.companyScope}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s, alignItems: 'stretch' },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  row: { gap: spacing.xs, paddingHorizontal: spacing.l, paddingVertical: spacing.s },
  note: { ...typography.footnote, color: colors.text.gray },
});
