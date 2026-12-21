import { useRouter } from 'expo-router';
import { StyleSheet, Text } from 'react-native';
import { SheetSurface } from '@/ui/sheet/SheetSurface';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, typography } from '@/ui/theme';
import { calendarDetailTexts } from './calendarDetailTexts';
import { detailKinds, requestOf } from './detailKinds';
import type { DetailKind, DetailModule, DetailParams, DetailTargets } from './detailModule';

/** Detail druhu `kind` nad serverem: modul druhu přečte data a složí kartu. */
function KindDetail<Kind extends DetailKind>({ kind, target, companyId, onClose }: { kind: Kind; target: DetailTargets[Kind]; companyId: string; onClose: () => void }) {
  const { Detail }: DetailModule<DetailTargets[Kind]> = detailKinds[kind];

  return <Detail companyId={companyId} target={target} onClose={onClose} />;
}

/**
 * Detail po klepnutí na kalendář v rozhovoru (#606, návrh 7f): spodní list přes rozhovor jako vstup do šuplíku,
 * modální je trasa sama (průhledná, `(app)/_layout`). Druh (`kind`) a údaje (`params`) jsou z adresy; druh, který
 * aplikace nezná, nebo adresa bez údajů list s větou a křížkem. Odejít jde jen jednou: druhé ťuknutí už druhé `back` nepošle.
 */
export function CalendarDetailScreen({ companyId, kind, params }: { companyId: string; kind: string; params: DetailParams }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const onClose = once(() => router.back());
  const request = requestOf(kind, params);

  if (request === null) {
    return (
      <SheetSurface title={calendarDetailTexts.appointmentTitle} onClose={onClose}>
        <Text style={styles.unknown}>{calendarDetailTexts.unknownDetail}</Text>
      </SheetSurface>
    );
  }
  const { kind: known, ...target } = request;

  return <KindDetail kind={known} target={target} companyId={companyId} onClose={onClose} />;
}

const styles = StyleSheet.create({
  unknown: { ...typography.footnote, color: colors.text.gray },
});
