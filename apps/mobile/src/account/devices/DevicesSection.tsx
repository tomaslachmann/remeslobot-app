import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import type { ConfirmationMethod } from '@/biometrics/biometricTexts';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { useServices } from '@/services/ServicesContext';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { Button } from '@/ui/controls/button/Button';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { deviceRows, type DeviceRow } from './deviceRows';
import { deviceTexts as texts } from './deviceTexts';
import { useDevices, useSignOutDevice, type DevicesRead, type OwnDevice } from './useDevices';

/**
 * Oddíl Zařízení v Účtu (#1632, UC-5): zařízení, na kterých je uživatel přihlášený, a u cizího
 * „Odhlásit“ potvrzené podpisem tohoto telefonu (potvrzovací list, pak obličej nebo kód). Telefon,
 * který podepisovat neumí, list nedostane: odhlášení rovnou řekne proč (`unsupported`, TODO(#1785) Android).
 * Tento telefon se odhlašuje dole na obrazovce, ne tady.
 */
export function DevicesSection() {
  const { signer, biometricLock } = useServices();
  const read = useDevices();
  const { signOut, busy, error } = useSignOutDevice();
  const [pending, setPending] = useState<OwnDevice | null>(null);

  return (
    <DevicesView
      read={read}
      now={new Date()}
      method={biometricLock.confirmationMethod()}
      busy={busy}
      error={error}
      pending={pending}
      onSignOut={(device) => (signer.supported ? setPending(device) : signOut(device))}
      onConfirm={() => {
        if (pending !== null) signOut(pending);
        setPending(null);
      }}
      onClose={() => setPending(null)}
    />
  );
}

type ViewProps = {
  readonly read: DevicesRead;
  /** Kdy je „dnes“ (pro „dnes 14:02“). */
  readonly now: Date;
  /** Čím tenhle telefon potvrzuje (text potvrzovacího listu). */
  readonly method: ConfirmationMethod;
  /** Odhlášení běží. */
  readonly busy: boolean;
  /** Proč se odhlášení nepovedlo (podpis, server, spojení). */
  readonly error: string | null;
  /** Zařízení, jehož potvrzovací list je otevřený. */
  readonly pending: OwnDevice | null;
  readonly onSignOut: (device: OwnDevice) => void;
  readonly onConfirm: () => void;
  readonly onClose: () => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, řádky zařízení, neúspěch odhlášení a potvrzovací list. */
export function DevicesView({ read: { devices, loading, failure, retry }, now, method, busy, error, pending, onSignOut, onConfirm, onClose }: ViewProps) {
  const rows = devices === null ? [] : deviceRows(devices, now);
  const confirming = rows.find(({ device }) => device.id === pending?.id) ?? null;

  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <ReadStatus loaded={devices !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {error === null ? null : <InfoStrip kind="warning" message={error} />}
      {rows.length === 0 ? null : (
        <RowGroup>
          {rows.map((row) => (
            <DeviceListRow key={row.device.id} row={row} busy={busy} onSignOut={onSignOut} />
          ))}
        </RowGroup>
      )}
      <SignOutSheet row={confirming} method={method} onConfirm={onConfirm} onClose={onClose} />
    </View>
  );
}

function DeviceListRow({ row, busy, onSignOut }: { row: DeviceRow; busy: boolean; onSignOut: (device: OwnDevice) => void }) {
  const { device, name, lastUsed, current, signable } = row;

  return (
    <ListRow
      title={name}
      subtitle={lastUsed}
      {...(current ? { trailing: { kind: 'value', text: texts.thisPhone } as const } : {})}
      {...(signable ? { action: { label: texts.signOut, accessibilityLabel: texts.signOutSpoken(name, lastUsed), onPress: () => !busy && onSignOut(device) } } : {})}
    />
  );
}

/**
 * Potvrzovací list před podpisem odhlášení cizího zařízení (#1632, rozhodnutí zakladatele 25. 11. 2026
 * v #82): kterého zařízení se to týká, co se stane a jediné „Podepsat a odhlásit“. Zavření nic neodešle.
 * Obličej nebo kód pak vyžádá systém při podpisu.
 */
function SignOutSheet({ row, method, onConfirm, onClose }: { row: DeviceRow | null; method: ConfirmationMethod; onConfirm: () => void; onClose: () => void }) {
  return (
    <BottomSheet visible={row !== null} title={texts.sheetTitle} onClose={onClose}>
      {row === null ? null : (
        <View style={styles.body}>
          <Text style={styles.lead}>{texts.sheetLead(row.name, row.lastUsed)}</Text>
          <Text style={styles.explain}>{texts.sheetExplain(method)}</Text>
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
  body: { gap: spacing.m },
  lead: { ...typography.callout, color: colors.text.ink },
  explain: { ...typography.footnote, color: colors.text.gray },
  actions: { gap: spacing.s },
});
