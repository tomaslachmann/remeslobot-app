import { StyleSheet, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { ExportAllCard } from '@/ui/drawer/exportAll/ExportAllCard';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { useCompanyExport } from './useCompanyExport';

/** „Odnes si všechno“ pod dlaždicemi Šuplíku (návrh 10b, #1623): karta a pod ní, proč to neprošlo. */
export function ExportAll({ companyId }: { companyId: string }) {
  const { status, action, busy, disabled, problem, press } = useCompanyExport(companyId);

  // Změnu stavu (připravuje se, hotovo) čtečka sama nezaznamená.
  useAnnouncement(status);

  return (
    <View style={styles.export}>
      <ExportAllCard status={status} action={action} busy={busy} disabled={disabled} onDownload={press} />
      {problem === null ? null : <InfoStrip kind="warning" message={problem} />}
    </View>
  );
}

const styles = StyleSheet.create({
  export: { gap: spacing.s },
});
