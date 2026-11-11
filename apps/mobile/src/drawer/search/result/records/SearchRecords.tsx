import type { ComponentType } from 'react';
import { StyleSheet, View } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { spacing } from '@/ui/theme';
import type { RecordCardProps } from '../../../records/kinds/recordKind';
import { recordKind } from '../../../records/kinds/recordKinds';
import type { RecordRow } from '../../../records/recordSource';
import { RecordListRow } from '../../../records/row/RecordListRow';

type Props = {
  /** Záznamy pod větou Báry v pořadí, v jakém je k ní dala. */
  records: readonly RecordRow[];
  /** Dnešek firmy pro kartu („zítra 7:30“); `null`, dokud nepřišel. */
  today: string | null;
  /** Ťuknutí na záznam, který má detail (`useOpenRecord`). */
  onOpen: (row: RecordRow) => void;
};

/** Úsek záznamů: řádky jdoucí po sobě v jedné skupině, nebo jeden záznam se svou kartou. */
type Run = { readonly key: string; readonly rows: RecordRow[] } | { readonly key: string; readonly row: RecordRow; readonly Card: ComponentType<RecordCardProps> };

/** Záznamy po úsecích v pořadí, jak přišly: druh s kartou stojí sám, ostatní řádky jdoucí po sobě sdílejí skupinu. */
function runsOf(records: readonly RecordRow[]): readonly Run[] {
  const runs: Run[] = [];

  for (const row of records) {
    const Card = recordKind(row.kind)?.card;
    const last = runs[runs.length - 1];

    if (Card !== undefined) runs.push({ key: row.address, row, Card });
    else if (last !== undefined && 'rows' in last) last.rows.push(row);
    else runs.push({ key: row.address, rows: [row] });
  }

  return runs;
}

/**
 * Záznamy pod větou Báry ve výsledku hledání. Druh, který má kartu (zakázka, `JobCard`), se ukáže
 * stejnou kartou jako ve své přihrádce; ostatní jsou řádky ve skupině (`RecordListRow`). Pořadí
 * zůstává, jak ho Bára dala, proto se skupina řádků kartou rozdělí.
 *
 * Karta ukazuje údaje z řádku, jak ho Bára četla, když odpovídala (věta stavu, průběh, ztlumení);
 * uložená odpověď se nepřepočítává (#986, recenze #980). Den a datum pokračování jsou pevné, jen
 * „dnes“ a „zítra“ se k nim řekne podle dneška firmy teď.
 */
export function SearchRecords({ records, today, onOpen }: Props) {
  return (
    <View style={styles.records}>
      {runsOf(records).map((run) =>
        'rows' in run ? (
          <RowGroup key={run.key}>
            {run.rows.map((row) => (
              <RecordListRow key={row.address} row={row} onOpen={onOpen} />
            ))}
          </RowGroup>
        ) : (
          <run.Card key={run.key} row={run.row} today={today} onOpen={onOpen} />
        ),
      )}
    </View>
  );
}

/** Stejná mezera jako mezi kartami v přihrádce Zakázky. */
const styles = StyleSheet.create({ records: { gap: spacing.ml } });
