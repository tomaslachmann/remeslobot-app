import { useState, type ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { openPhoneSettings } from '@/access/phoneAccess';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { Button } from '@/ui/controls/button/Button';
import { Switch } from '@/ui/controls/switch/Switch';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { accessRows, type AccessRow } from './kinds/accessKinds';
import { accessStatusOf } from './kinds/accessStatuses';
import { accessTexts as texts } from './accessTexts';
import { useAccessGrants, useChangeAccess, type AccessGrantsRead } from './useAccessGrants';

/**
 * Oddíl Přístupy v Účtu (#1636, UC-4): přístupy, které dnes něco dělají (oznámení, kalendář, kontakty), s vypínačem, větou co
 * Bára vidí a co ne a po vypnutí větou, co bez něj nejde. Vypnutí maže data, proto se napřed potvrdí a potvrzení
 * řekne co; druh, u kterého není co smazat (`forgets` chybí), vypíná jen nastavení telefonu a vypínač ho otevře.
 * Vypínače jsou přímo v Účtu (rozhodnutí zakladatele 25. 11. 2026 v #82). Vypínač je aktivní i u přístupu, který
 * Bára nabídla a čeká na kartě: zapnutí z Účtu je táž cesta jako „Povolit“ na kartě a server kartu zároveň vyřídí
 * (rozhodnutí zakladatele 21. 12. 2026 v #1636).
 */
export function AccessGrantsSection({ companyId }: { companyId: string }) {
  const { change, busy, denied, error } = useChangeAccess(companyId);
  const [pending, setPending] = useState<AccessRow | null>(null);

  return (
    <AccessGrantsView
      read={useAccessGrants(companyId)}
      busy={busy}
      error={error}
      pending={pending}
      denied={denied}
      available={(row) => row.module.permission?.available() ?? true}
      status={(row) => <KindStatus row={row} companyId={companyId} />}
      onToggle={(row) => {
        if (!row.on) change(row);
        else if (row.module.forgets === undefined) openPhoneSettings();
        else setPending(row);
      }}
      onConfirm={() => {
        if (pending !== null) change(pending);
        setPending(null);
      }}
      onClose={() => setPending(null)}
    />
  );
}

/** Stav zapnutého přístupu z registru `accessStatuses`; jádro oddílu neví, o jaký druh jde. Hook druhu se pro řádek nemění. */
function KindStatus({ row, companyId }: { row: AccessRow; companyId: string }) {
  const status = accessStatusOf(row.grant.kind)(companyId);

  return status === null ? null : <InfoStrip kind={status.kind} message={status.message} action={status.action} />;
}
type ViewProps = {
  readonly read: AccessGrantsRead;
  /** Změna běží: vypínače jsou neaktivní. */
  readonly busy: boolean;
  /** Proč se změna nepovedla (server, spojení). */
  readonly error: string | null;
  /** Přístup, jehož potvrzovací list je otevřený. */
  readonly pending: AccessRow | null;
  readonly denied: string | null;
  readonly available: (row: AccessRow) => boolean;
  /** Co se u zapnutého přístupu právě děje; bez něj (Storybook) řádek stav nemá. */
  readonly status?: (row: AccessRow) => ReactNode;
  readonly onToggle: (row: AccessRow) => void;
  readonly onConfirm: () => void;
  readonly onClose: () => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, řádky přístupů, neúspěch vypnutí a potvrzovací list. */
export function AccessGrantsView({ read: { grants, loading, failure, retry }, busy, error, pending, denied, available, status, onToggle, onConfirm, onClose }: ViewProps) {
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
            <AccessRowView key={row.grant.kind} row={row} busy={busy} available={available(row)} denied={denied === row.grant.kind} status={status} onToggle={onToggle} />
          ))}
        </RowGroup>
      )}
      <RevokeSheet row={pending} available={pending !== null && available(pending)} onConfirm={onConfirm} onClose={onClose} />
    </View>
  );
}

function AccessRowView({ row, busy, available, denied, status, onToggle }: Pick<ViewProps, 'busy' | 'onToggle' | 'status'> & { row: AccessRow; available: boolean; denied: boolean }) {
  const assistant = useAssistant();
  const { module, on, grant } = row;
  const showSwitch = on || available;
  const notes = [module.sees(assistant), module.hidden];
  if (grant.state === 'revoked') notes.push(module.without(assistant));
  // Povolení systému telefonu po vypnutí zůstává (UC-4 v #82); druh bez něj (`permission`) o něm nemluví a druh, který se
  // vypíná jen v telefonu (bez `forgets`), to říká sám.
  if (grant.state === 'revoked' && module.permission !== undefined && module.forgets !== undefined) notes.push(texts.alsoInPhoneSettings);
  if (!showSwitch) notes.push(texts.turnOnImpossible);

  return (
    <View style={styles.row}>
      {showSwitch ? (
        <Switch label={module.title} hint={notes.join(' ')} value={on} disabled={busy} onToggle={() => onToggle(row)} />
      ) : (
        <Text style={styles.lead}>{module.title}</Text>
      )}
      {/* U vypínače čtečka přečte věty v nápovědě. Bez něj se čtou samostatně. */}
      <View accessibilityElementsHidden={showSwitch} importantForAccessibility={showSwitch ? 'no-hide-descendants' : 'auto'} style={styles.notes}>
        {notes.map((note) => (
          <Text key={note} style={styles.note}>
            {note}
          </Text>
        ))}
      </View>
      {denied && !on && showSwitch ? (
        <InfoStrip kind="warning" message={(module.denied ?? proposalTexts.accessOffer.denied)(assistant)}
          action={{ label: proposalTexts.accessOffer.openSettings, onPress: openPhoneSettings }} />
      ) : null}
      {on ? status?.(row) : null}
    </View>
  );
}

/** Potvrzení před vypnutím. Zavření nic nevypne. */
function RevokeSheet({ row, available, onConfirm, onClose }: { available: boolean; row: AccessRow | null; onConfirm: () => void; onClose: () => void }) {
  const assistant = useAssistant();

  return (
    <BottomSheet visible={row !== null} title={row === null ? texts.sheetTitle('') : texts.sheetTitle(row.module.title)} onClose={onClose}>
      {row === null ? null : (
        <View style={styles.body}>
          <Text style={styles.lead}>{row.module.forgets?.(assistant)}</Text>
          {available ? null : <Text style={styles.explain}>{texts.turnOnImpossible}</Text>}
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
