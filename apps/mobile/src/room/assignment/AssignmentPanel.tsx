import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { assignmentReport } from './assignmentReport';
import { assignmentTexts as texts } from './assignmentTexts';
import { AssignmentSheet } from './AssignmentSheet';
import type { AssignmentState } from './useRoomAssignment';

type Props = {
  /** Místnost zatím nepatří žádnému člověku (`room.person` je `null`). */
  unassigned: boolean;
  assignment: AssignmentState;
  now: Date;
};

/**
 * Přiřazení v místnosti (#477) pod hlavičkou: v místnosti bez člověka věta a „Přiřadit člověka“,
 * které otevře list. Po přiřazení Bára hned řekne, kolik zpráv přibylo a které zůstaly bez odpovědi
 * (rozhodnutí zakladatele 5. 11. 2026); věta zůstane, dokud ji řemeslník neodklepne.
 */
export function AssignmentPanel({ unassigned, assignment, now }: Props) {
  if (assignment.conflict !== null) {
    // Místnost mezitím přiřadil někdo jiný: po načtení má člověka, věta musí zůstat, dokud ji řemeslník neodklepne.
    return (
      <View style={styles.panel}>
        <InfoStrip kind="warning" message={assignment.conflict} />
        <Button label={texts.report.dismiss} variant="secondary" size="S" onPress={assignment.dismissConflict} />
      </View>
    );
  }
  if (assignment.assigned !== null) {
    const { summary, lines } = assignmentReport(assignment.assigned, now);

    return (
      <View style={styles.panel}>
        {/* Řádky zpráv jsou součástí proužku, ať je čtečka ohlásí s větou. */}
        <InfoStrip kind="info" message={[summary, ...lines].join('\n')} />
        <Button label={texts.report.dismiss} variant="secondary" size="S" onPress={assignment.dismiss} />
      </View>
    );
  }
  if (!unassigned) return null;

  return (
    <View style={styles.panel}>
      <InfoStrip kind="info" message={texts.prompt} />
      <Button label={texts.open} icon="users" variant="secondary" size="M" onPress={assignment.show} />
      <AssignmentSheet assignment={assignment} />
    </View>
  );
}

const styles = StyleSheet.create({
  panel: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.s, alignItems: 'flex-start' },
});
