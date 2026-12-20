import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { Button } from '@/ui/controls/button/Button';
import { Switch } from '@/ui/controls/switch/Switch';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { accessRows, type AccessRow } from './kinds/accessKinds';
import { accessTexts as texts } from './accessTexts';
import { useAccessGrants, useRevokeAccess, type AccessGrantsRead } from './useAccessGrants';

/**
 * Oddíl Přístupy v Účtu (#1636, UC-4): přístupy, které dnes něco dělají (kalendář, kontakty), s vypínačem, větou co
 * Bára vidí a co ne a po vypnutí větou, co bez něj nejde. Vypnutí maže data, proto se napřed potvrdí a potvrzení
 * řekne co. Vypínače jsou přímo v Účtu (rozhodnutí zakladatele 25. 11. 2026 v #82).
 */
export function AccessGrantsSection({ companyId }: { companyId: string }) {
  const { revoke, busy, error } = useRevokeAccess(companyId);
  const [pending, setPending] = useState<AccessRow | null>(null);

  return (
    <AccessGrantsView
      read={useAccessGrants(companyId)}
      busy={busy}
      error={error}
      pending={pending}
      onAskOff={setPending}
      onConfirm={() => {
        if (pending !== null) revoke(pending);
        setPending(null);
      }}
      onClose={() => setPending(null)}
    />
  );
}

type ViewProps = {
  readonly read: AccessGrantsRead;
  /** Vypnutí běží: vypínače jsou neaktivní. */
  readonly busy: boolean;
  /** Proč se vypnutí nepovedlo (server, spojení). */
  readonly error: string | null;
  /** Přístup, jehož potvrzovací list je otevřený. */
  readonly pending: AccessRow | null;
  readonly onAskOff: (row: AccessRow) => void;
  readonly onConfirm: () => void;
  readonly onClose: () => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, řádky přístupů, neúspěch vypnutí a potvrzovací list. */
export function AccessGrantsView({ read: { grants, loading, failure, retry }, busy, error, pending, onAskOff, onConfirm, onClose }: ViewProps) {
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
            <AccessRowView key={row.grant.kind} row={row} busy={busy} onAskOff={onAskOff} />
          ))}
        </RowGroup>
      )}
      <RevokeSheet row={pending} onConfirm={onConfirm} onClose={onClose} />
    </View>
  );
}

function AccessRowView({ row, busy, onAskOff }: { row: AccessRow; busy: boolean; onAskOff: (row: AccessRow) => void }) {
  const { module, on } = row;
  const notes = [module.sees, module.hidden, ...(on ? [] : [module.without, texts.turnOnImpossible])];

  return (
    <View style={styles.row}>
      <Switch label={module.title} hint={notes.join(' ')} value={on} disabled={busy || !on} onToggle={() => onAskOff(row)} />
      {/* Čtečka je čte jako nápovědu vypínače, ne podruhé zvlášť. */}
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.notes}>
        {notes.map((note) => (
          <Text key={note} style={styles.note}>
            {note}
          </Text>
        ))}
      </View>
    </View>
  );
}

/** Potvrzení před vypnutím: co se smaže a že zpět to z Účtu nejde. Zavření nic nevypne. */
function RevokeSheet({ row, onConfirm, onClose }: { row: AccessRow | null; onConfirm: () => void; onClose: () => void }) {
  return (
    <BottomSheet visible={row !== null} title={row === null ? texts.sheetTitle('') : texts.sheetTitle(row.module.title)} onClose={onClose}>
      {row === null ? null : (
        <View style={styles.body}>
          <Text style={styles.lead}>{row.module.forgets}</Text>
          <Text style={styles.explain}>{texts.turnOnImpossible}</Text>
          <View style={styles.actions}>
            <Button label={texts.sheetConfirm} onPress={onConfirm} />
            <Button label={texts.sheetCancel} variant="secondary" onPress={onClose} />
          </View>
        </View>
      )}
    </BottomSheet>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s, alignItems: 'stretch' },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  row: { gap: spacing.xs, paddingHorizontal: spacing.l, paddingVertical: spacing.s },
  notes: { gap: spacing.xs },
  note: { ...typography.footnote, color: colors.text.gray },
  body: { gap: spacing.m },
  lead: { ...typography.callout, color: colors.text.ink },
  explain: { ...typography.footnote, color: colors.text.gray },
  actions: { gap: spacing.s },
});
