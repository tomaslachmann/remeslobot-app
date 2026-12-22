import { useRouter } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { drawerTexts } from '@/drawer/drawerTexts';
import { DrawerPage } from '@/drawer/page/DrawerPage';
import { useRecordExits, type RecordBack } from '@/drawer/records/detail/useRecordExits';
import { jobsSection } from '@/drawer/sections/jobs/jobsSection';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { dayOf } from '@/time/calendar/dayOf';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { SignaturePad } from '@/ui/controls/signaturePad/SignaturePad';
import { hasInk } from '@/ui/controls/signaturePad/strokes';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { handoverTexts as texts } from './handoverTexts';
import type { HandoverProtocol } from './signature/signHandoverProtocol';
import { useHandoverProtocol, type HandoverProtocolState } from './useHandoverProtocol';

/**
 * Předávací protokol `protocolId` firmy `companyId` s podpisem zákazníka prstem (#280, UC-8). Řemeslník protokol
 * otevře a podá telefon zákazníkovi; po uložení podpisu je protokol neměnný a zakázka dokončená. Zpět vede na
 * zakázku protokolu: je-li pod obrazovkou, zásobník se k ní vrátí, jinak (odkaz zvenku) ji nahradí. Dokud protokol
 * nepřišel, vede zpět do přihrádky Zakázky.
 */
export function HandoverProtocolScreen({ companyId, protocolId }: { companyId: string; protocolId: string }) {
  const state = useHandoverProtocol(companyId, protocolId);
  const router = useRouter();
  const once = useLeaveOnce();
  const [now] = useState(() => new Date());
  const { back: toJobs } = useRecordExits(companyId, undefined, jobsSection, drawerTexts.jobs.detail.back);
  const jobId = state.read.data?.job_id;
  const back: RecordBack =
    jobId === undefined ? toJobs : { ...texts.backToJob, onPress: once(() => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: companyId, job: jobId } })) };

  return <HandoverProtocolView state={state} year={now.getFullYear()} back={back} />;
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
 * Podepsaný protokol se jen čte a dole je cesta zpět na zakázku.
 */
export function HandoverProtocolView({ state, year, back }: ViewProps) {
  const { data: protocol, loading, failure, retry, retryable } = state.read;
  const signed = protocol !== null && protocol.signed_at !== null;
  useAnnouncement(state.justSigned ? texts.justSigned : null);

  return (
    <DrawerPage {...(protocol === null ? {} : { bar: signed ? <Button label={back.label} onPress={back.onPress} /> : <SignBar state={state} /> })}>
      <PageHeader title={texts.title} back={back} />
      <ReadStatus loaded={protocol !== null} loading={loading} failure={failure} retry={retry} retryable={retryable} loadingLabel={texts.loading} />
      {protocol === null ? null : <ProtocolBody protocol={protocol} year={year} justSigned={state.justSigned} />}
    </DrawerPage>
  );
}

/** Stav podpisu (jen u podepsaného), co se předává, výhrady a počet fotek. */
function ProtocolBody({ protocol, year, justSigned }: { protocol: HandoverProtocol; year: number; justSigned: boolean }) {
  return (
    <>
      {protocol.signed_at === null ? null : <Text style={styles.signed}>{justSigned ? texts.justSigned : texts.signedOn(dayOf(protocol.signed_at, year))}</Text>}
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
        <Text style={styles.text}>{protocol.reservations ?? texts.noReservations}</Text>
      </View>
      {protocol.photo_file_ids.length === 0 ? null : <Text style={styles.note}>{texts.photos(protocol.photo_file_ids.length)}</Text>}
    </>
  );
}

/**
 * Podpis dole na palec: plocha, smazání, věta o neúspěchu a uložení. Čtečka je čte ve stejném pořadí jako oko
 * a větu o neúspěchu ohlásí, jakmile se objeví.
 */
function SignBar({ state: { signature, draw, clear, save, saving, online, failure } }: { state: HandoverProtocolState }) {
  const inked = hasInk(signature);
  const notice = online ? failure : texts.offline;
  useAnnouncement(notice);

  return (
    <View style={styles.bar}>
      <SignaturePad signature={signature} onChange={draw} disabled={saving} placeholder={texts.pad.placeholder} accessibilityLabel={texts.pad.label} valueText={texts.pad} />
      <View style={styles.clear}>
        <Button label={texts.clear} variant="secondary" size="S" disabled={signature.strokes.length === 0 || saving} accessibilityHint={texts.clearHint} onPress={clear} />
      </View>
      {notice === null ? null : <Text style={styles.failed}>{notice}</Text>}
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
