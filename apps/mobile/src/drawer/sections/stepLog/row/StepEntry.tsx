import { useEffect, useRef } from 'react';
import { StyleSheet, View } from 'react-native';
import { clockOf } from '@/conversation/blocks/calendar/calendarDates';
import { useReaderGender, type ReaderGender } from '@/session/useReaderGender';
import { StepLogRow } from '@/ui/drawer/stepLog/StepLogRow';
import type { StepLogRowProps } from '@/ui/drawer/stepLog/stepLogKinds';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { useCountdown } from '@/ui/useCountdown';
import type { StepForm } from '../kinds/stepKinds';
import { stepState } from '../state/stepStates';
import { stepSubject, type StepSubject } from '../subject/stepSubjects';
import { useUndoStep } from '../undo/useUndoStep';
import type { DrawerStep } from '../useSteps';

type Row = StepSubject & { readonly time: string; readonly origin: string; readonly onOpen: () => void; readonly onUndo?: () => void };

/** Podoba řádku z registru řádků deníku (`stepLogKinds`); zahozený krok vrátit nejde. */
const rows: { readonly [Form in StepForm]: (row: Row) => StepLogRowProps } = {
  taken: ({ time, icon, title, origin, onOpen, onUndo }) => ({ state: 'taken', time, icon, step: title, origin, onOpen, ...(onUndo ? { onUndo } : {}) }),
  discarded: ({ time, title, origin, onOpen }) => ({ state: 'discarded', time, step: title, reason: origin, onOpen }),
};

type Props = {
  companyId: string;
  step: DrawerStep;
  /** Ťuknutí na krok: zpátky tam, kde se stal. */
  onOpen: (step: DrawerStep) => void;
};

/**
 * Jeden krok deníku firmy `companyId` s vrácením. „Vrátit“ je jen u zprávy, která ještě nedošla
 * k zákazníkovi: server pošle `undo_until` a tlačítko zmizí, jakmile uplyne (hodiny telefonu se
 * můžou lišit, konečné slovo má server), a deník se jednou načte znovu, ať řádek neříká „čeká na odeslání“. Když vrácení neprojde, řekne to věta přímo pod krokem;
 * zůstane, i když se seznam mezitím obnoví.
 */
export function StepEntry({ companyId, step, onOpen }: Props) {
  const { message } = step;
  const undo = useUndoStep(companyId);
  const reader = useReaderGender();
  const deadline = Date.parse(message?.undo_until ?? '');
  const { remaining } = useCountdown(Number.isNaN(deadline) ? 0 : (deadline - Date.now()) / 1000);
  const counting = useRef(false);
  const stillQueued = message !== null && message.undo_until !== null;
  // Odpočet doběhl: server už stav možná změnil, deník se načte jednou znovu. Další obnovení
  // nepřijde, ani když zpráva zůstane stejná (odpočet už neběží).
  useEffect(() => {
    if (remaining > 0) counting.current = true;
    else if (counting.current) {
      counting.current = false;
      if (stillQueued) void undo.refresh();
    }
  }, [remaining, stillQueued, undo]);
  const undoable = stillQueued && (remaining > 0 || undo.running);

  return <StepEntryView step={step} reader={reader} onOpen={() => onOpen(step)} failure={undo.failure} {...(undoable ? { onUndo: () => undo.run(message) } : {})} />;
}

type ViewProps = {
  step: DrawerStep;
  /** Rod toho, kdo čte: „schválila jsi ty“, nebo „schválil jsi ty“ (#992). */
  reader: ReaderGender;
  onOpen: () => void;
  /** Vrátit krok; jen když ještě jde. */
  onUndo?: () => void;
  /** Proč vrácení neprošlo, nebo `null`. */
  failure: string | null;
};

/**
 * Krok deníku nad daty odkudkoli (přihrádka, Storybook; návrh „Řádek deníku“, 11h): čas, co Bára
 * udělala a komu, jak to dopadlo a ikona; pod ním věta o vrácení, které neprošlo.
 */
export function StepEntryView({ step, reader, onOpen, onUndo, failure }: ViewProps) {
  const { form, origin } = stepState(step, reader);
  const row = rows[form]({ ...stepSubject(step), time: clockOf(step.at), origin, onOpen, ...(onUndo ? { onUndo } : {}) });

  return (
    <View>
      <StepLogRow {...row} />
      {failure === null ? null : (
        <View style={styles.failure}>
          <InfoStrip kind="warning" message={failure} />
        </View>
      )}
    </View>
  );
}

const styles = StyleSheet.create({ failure: { paddingHorizontal: spacing.l, paddingBottom: spacing.m } });
