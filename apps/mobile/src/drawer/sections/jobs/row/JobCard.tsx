import { memo } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { Badge } from '@/ui/status/badge/Badge';
import { Progress } from '@/ui/status/progress/Progress';
import { colors, minimumTouchTarget, opacity, radii, shadows, spacing, typography } from '@/ui/theme';
import type { RecordCardProps } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';
import { quoteLine } from '../detail/money/jobMoneyLine';
import { jobBadge } from '../sentence/jobBadge';
import { mutedNote, progressNote } from './jobNotes';

/**
 * Zakázka jako samostatná karta (návrh 11c), v přihrádce Zakázky i ve výsledku hledání (#986):
 * vlevo avatar zákazníka v jeho barvě s iniciálou od modelu, název a podtitul ze serveru, vpravo odznak s větou stavu (nebo
 * slovem stavu) a pod tím průběh rozdělané práce. Nabídka, na kterou zákazník 14 dní nenapsal,
 * je ztlumená: bez stínu a odznaku. O nabídce je na kartě jediný řádek.
 *
 * Karta je jedno tlačítko do detailu; čtečka ji čte jako celek v pořadí, jak ji vidí oko. Avatar
 * přeskočí (jméno je v podtitulu) a průběh přečte slovy pod ním. S velkým písmem karta roste,
 * nic se nezkracuje. `today` je dnešek firmy pro „dnes“ a „zítra“ u pokračování (`null`, dokud
 * nepřišel), `onOpen` otevře detail zakázky.
 *
 * Karta je `memo`: když se seznam překreslí (další stránka, čtení hledání), karta se stejným
 * řádkem a dneškem se nekreslí znovu; `onOpen` proto musí být stálé (`useOpenRecord`).
 *
 * TODO(#292): výměra v podtitulu („· 31 m²“), až zakázka ponese zaměření.
 *
 * Podtitul nese nabídku se slovem stavu („· nabídka 12 546 Kč, přijata“, ztlumená „· nabídka 12 546 Kč · odeslána
 * 22. 10., bez odpovědi“), stejnou jako detail zakázky (#1526); peníze posílá server jen vlastníkovi. Ztlumená karta bez
 * částky (server peníze neposlal nebo zakázka nabídku nemá) má místo toho řádek „nabídka 22. 10. · bez odpovědi“.
 */
export const JobCard = memo(function JobCard({ row, today, onOpen }: RecordCardProps) {
  const { job } = row;
  const muted = job?.muted === true;
  const badge = muted ? undefined : jobBadge(row.status, job);
  const money = job?.money ?? null;
  const offer = money === null ? undefined : quoteLine(money, muted ? { since: job?.quoted_at ?? null, today } : undefined);
  const note = muted && offer === undefined ? mutedNote(job?.quoted_at ?? null, today) : null;
  const progress = job?.progress ?? null;
  const progressWords = progress === null ? null : progressNote(progress, today);
  const subtitle = [row.subtitle, offer].filter((part) => part != null).join(' · ');
  const label = [row.title, subtitle || null, note?.join(', '), badge?.text, progressWords?.join(', ')].filter((part) => part != null).join(', ');

  return (
    <Pressable accessible accessibilityRole="button" accessibilityLabel={label} onPress={() => onOpen(row)} style={[styles.card, muted ? styles.muted : styles.raised]}>
      <View style={styles.head}>
        {job === null ? null : (
          <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            <Avatar kind="person" personId={recordId(job.customer.address)} name={job.customer.name ?? row.title} initials={job.customer.initial ?? ''} size="small" />
          </View>
        )}
        <View style={styles.texts}>
          <Text style={styles.title}>{row.title}</Text>
          {subtitle === '' ? null : <Text style={styles.subtitle}>{subtitle}</Text>}
          {note === null ? null : <Text style={styles.subtitle}>{note.join(' · ')}</Text>}
        </View>
        {badge === undefined ? null : (
          <View style={styles.badge}>
            <Badge kind={badge.kind} text={badge.text} />
          </View>
        )}
      </View>
      {progress === null || progressWords === null ? null : (
        <>
          <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            <Progress kind="split" done={progress.day} total={progress.days} label={progressWords.join(', ')} />
          </View>
          <Text style={styles.progress}>{progressWords.join(' · ')}</Text>
        </>
      )}
    </Pressable>
  );
});

const styles = StyleSheet.create({
  card: {
    minHeight: minimumTouchTarget,
    padding: spacing.l,
    gap: spacing.m,
    borderWidth: 1,
    borderColor: colors.line.divider,
    borderRadius: radii.card,
    backgroundColor: colors.fill.paper,
  },
  raised: { boxShadow: [shadows.card] },
  muted: { opacity: opacity.muted },
  head: { flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  texts: { flex: 1, minWidth: 0 },
  /** S velkým písmem dostane odznak nejvýš necelou polovinu, název se nezmáčkne. */
  badge: { flexShrink: 1, maxWidth: '45%', alignItems: 'flex-end' },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  subtitle: { ...typography.footnote, color: colors.text.gray },
  progress: { ...typography.footnote, color: colors.text.inkSoft },
});
