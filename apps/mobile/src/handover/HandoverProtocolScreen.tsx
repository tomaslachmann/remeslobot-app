import { Stack, useRouter } from 'expo-router';
import { useState } from 'react';
import { Keyboard, StyleSheet, Text, View } from 'react-native';
import { drawerTexts } from '@/drawer/drawerTexts';
import { DrawerPage } from '@/drawer/page/DrawerPage';
import type { RecordOrigin } from '@/drawer/records/row/recordOrigin';
import { useRecordExits, type RecordBack } from '@/drawer/records/detail/useRecordExits';
import { jobsSection } from '@/drawer/sections/jobs/jobsSection';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { dayOf } from '@/time/calendar/dayOf';
import { companyTimeZone } from '@/time/company/companyTimeZone';
import { zonedDate } from '@/time/zone/zonedDate';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { TextField } from '@/ui/controls/field/TextField';
import { SignaturePad } from '@/ui/controls/signaturePad/SignaturePad';
import { hasInk } from '@/ui/controls/signaturePad/strokes';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { handoverTexts as texts } from './handoverTexts';
import { UnsavedSignatureSheet } from './leaving/UnsavedSignatureSheet';
import { useUnsavedSignature } from './leaving/useUnsavedSignature';
import type { HandoverProtocol } from './signature/signHandoverProtocol';
import { useHandoverProtocol, type HandoverProtocolState } from './useHandoverProtocol';

/**
 * Předávací protokol `protocolId` firmy `companyId` s podpisem zákazníka prstem (#280, UC-8). Řemeslník protokol
 * otevře a podá telefon zákazníkovi; po uložení podpisu je protokol neměnný a zakázka dokončená. Zpět vede tam,
 * odkud se přišlo: s `origin` (karta v rozhovoru) o krok zpátky, jinak na zakázku protokolu: je-li pod obrazovkou, zásobník se k ní vrátí, jinak (odkaz zvenku) ji nahradí. Dokud protokol
 * nepřišel, vede zpět do přihrádky Zakázky.
 *
 * U nepodepsaného protokolu je vypnuté systémové gesto zpět: iOS 26 ho bere z celé plochy obrazovky, takže by tah
 * podpisu doprava obrazovku zavřel. S neuloženým podpisem nebo výhradou se odchod nejdřív zeptá.
 */
export function HandoverProtocolScreen({ companyId, protocolId, origin }: { companyId: string; protocolId: string; origin?: RecordOrigin | undefined }) {
  const state = useHandoverProtocol(companyId, protocolId);
  const router = useRouter();
  const once = useLeaveOnce();
  const [now] = useState(() => new Date());
  const { back: toJobs } = useRecordExits(companyId, undefined, jobsSection, drawerTexts.jobs.detail.back);
  const jobId = state.read.data?.job_id;
  const open = state.read.data?.signed_at === null;
  const unsaved = open && (state.note.trim() !== '' || hasInk(state.signature));
  const leaving = useUnsavedSignature(unsaved);
  const toJob = (job: string) => () => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: companyId, job } });
  // Zastavený odchod není odchod: kdo zůstane, musí moct pilulku ťuknout znovu.
  const leaveBy = (leave: () => void) => (unsaved ? leave : once(leave));
  const back: RecordBack =
    origin !== undefined
      ? { ...drawerTexts.records.backFrom[origin], onPress: leaveBy(() => router.back()) }
      : jobId === undefined
        ? toJobs
        : { ...texts.backToJob, onPress: leaveBy(toJob(jobId)) };

  return (
    <>
      <Stack.Screen options={{ gestureEnabled: !open }} />
      <HandoverProtocolView state={state} year={zonedDate(now, companyTimeZone()).year} back={back} />
      <UnsavedSignatureSheet {...leaving} />
    </>
  );
}

type ViewProps = {
  state: HandoverProtocolState;
  /** Letošní rok: den podpisu z jiného roku nese i rok. */
  year: number;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
};

/**
 * Podoba obrazovky nad daty odkudkoli (obrazovka, Storybook): co se předává, výhrady a kolik fotek k protokolu
 * patří. U nepodepsaného protokolu drží dole na palec plocha podpisu, „Smazat podpis“ a „Uložit podpis“; plocha je
 * mimo posuvný obsah, ať posouvání nepřeruší tah. Bez čáry na ploše, bez připojení a během ukládání uložit nejde.
 * Výhradu, kterou má zákazník při podpisu, připíše pod výhrady v protokolu; dokud se píše, je dole místo podpisu jen
 * „Hotovo“, ať pole nad klávesnicí zůstane vidět. Podepsaný protokol se jen čte a dole je cesta zpět.
 */
export function HandoverProtocolView({ state, year, back }: ViewProps) {
  const { data: protocol, loading, failure, retry, retryable } = state.read;
  const signed = protocol !== null && protocol.signed_at !== null;
  const [writing, setWriting] = useState(false);
  const [caret, setCaret] = useState<number | null>(null);
  // Kdo opravuje slovo uprostřed výhrady, tomu stránka na konec neujede.
  const followEnd = writing && (caret === null || caret >= state.note.length);
  useAnnouncement(state.justSigned ? texts.justSigned : null);
  const signing = writing ? <Button label={texts.written} onPress={Keyboard.dismiss} /> : <SignBar state={state} />;

  return (
    <DrawerPage followEnd={followEnd} {...(protocol === null ? {} : { bar: signed ? <Button label={back.label} onPress={back.onPress} /> : signing })}>
      <PageHeader title={texts.title} back={back} />
      <ReadStatus loaded={protocol !== null} loading={loading} failure={failure} retry={retry} retryable={retryable} loadingLabel={texts.loading} />
      {protocol === null ? null : <ProtocolBody protocol={protocol} state={state} year={year} onWriting={setWriting} onCaret={setCaret} />}
    </DrawerPage>
  );
}

/** Den podpisu v pásmu firmy; server posílá okamžik v UTC. */
function signedDay(signedAt: string, year: number): string {
  const at = zonedDate(new Date(signedAt), companyTimeZone());
  const two = (part: number) => String(part).padStart(2, '0');

  return dayOf(`${at.year}-${two(at.month)}-${two(at.day)}`, year);
}

/** Stav podpisu (jen u podepsaného), co se předává, výhrady s polem na další (jen před podpisem) a počet fotek. */
function ProtocolBody({ protocol, state: { note, writeNote, noteLimit, saving, justSigned }, year, onWriting, onCaret }: { protocol: HandoverProtocol; state: HandoverProtocolState; year: number; onWriting: (writing: boolean) => void; onCaret: (caret: number) => void }) {
  const open = protocol.signed_at === null;

  return (
    <>
      {protocol.signed_at === null ? null : <Text style={styles.signed}>{justSigned ? texts.justSigned : texts.signedOn(signedDay(protocol.signed_at, year))}</Text>}
      <View style={styles.part}>
        <Text accessibilityRole="header" style={styles.heading}>
          {texts.work}
        </Text>
        <Text style={styles.text}>{protocol.work}</Text>
      </View>
      <View style={styles.part}>
        <Text accessibilityRole="header" style={styles.heading}>
          {texts.reservations}
        </Text>
        {protocol.reservations === null && open && note.trim() !== '' ? null : <Text style={styles.text}>{protocol.reservations ?? texts.noReservations}</Text>}
        {open ? (
          <TextField
            label={texts.addReservation.label}
            placeholder={texts.addReservation.placeholder}
            multiline
            value={note}
            maxLength={noteLimit}
            editable={!saving}
            onChangeText={writeNote}
            onFocus={() => onWriting(true)}
            onBlur={() => onWriting(false)}
            onSelectionChange={({ nativeEvent }) => onCaret(nativeEvent.selection.end)}
          />
        ) : null}
      </View>
      {protocol.photo_file_ids.length === 0 ? null : <Text style={styles.note}>{texts.photos(protocol.photo_file_ids.length)}</Text>}
    </>
  );
}

/** Větu pod plochou nezvětšujeme nad tento násobek systémového písma: pruh je pevný a protokol s pilulkou zpět by nad ním neměl místo. */
const NOTICE_MAX_FONT_SCALE = 1.6;

/**
 * Podpis dole na palec: plocha, smazání, věta o neúspěchu a uložení. Čtečka je čte ve stejném pořadí jako oko
 * a větu o neúspěchu ohlásí, jakmile se objeví.
 */
function SignBar({ state: { signature, draw, clear, save, saving, online, failure, changed, read } }: { state: HandoverProtocolState }) {
  const inked = hasInk(signature);
  const notice = !online ? texts.offline : changed ? texts.changed : failure;
  useAnnouncement(notice);

  return (
    <View style={styles.bar}>
      {/* Nová verze protokolu zahodí i rozdělaný tah: začal nad starým textem. */}
      <SignaturePad key={read.data?.version} signature={signature} onChange={draw} disabled={saving} placeholder={texts.pad.placeholder} accessibilityLabel={texts.pad.label} valueText={texts.pad} />
      <View style={styles.clear}>
        <Button label={texts.clear} variant="secondary" size="S" disabled={signature.strokes.length === 0 || saving} accessibilityHint={texts.clearHint} onPress={clear} />
      </View>
      {notice === null ? null : <Text maxFontSizeMultiplier={NOTICE_MAX_FONT_SCALE} style={styles.failed}>{notice}</Text>}
      <Button label={texts.save} busy={saving} disabled={!inked || !online || saving} accessibilityHint={inked ? texts.saveHint : texts.saveEmptyHint} onPress={save} />
    </View>
  );
}

const styles = StyleSheet.create({
  part: { gap: spacing.xxs },
  heading: { ...typography.sectionTitle, ...textColorStyle(colors.text.ink) },
  text: { ...typography.body, ...textColorStyle(colors.text.ink) },
  note: { ...typography.footnote, ...textColorStyle(colors.text.gray) },
  signed: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink) },
  bar: { gap: spacing.s, paddingTop: spacing.s },
  clear: { alignItems: 'flex-end' },
  failed: { ...typography.callout, ...textColorStyle(colors.status.irreversible.foreground) },
});
