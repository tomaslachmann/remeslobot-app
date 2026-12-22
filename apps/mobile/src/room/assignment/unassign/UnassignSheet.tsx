import type { ReactNode } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import type { RoomMessage } from '@/room/history/roomSource';
import { messageTime } from '@/room/messages/time/messageTime';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import type { ReturnableRoom, Unassignment } from './unassignSource';
import { unassignTexts as texts } from './unassignTexts';
import type { UnassignState, UnassignStep } from './useRoomUnassign';

type Props = {
  rooms: readonly ReturnableRoom[];
  unassign: UnassignState;
  now: Date;
  /** Jak otevřít vrácenou místnost; `null`, když je to ta, ve které řemeslník stojí. */
  openRoom: (roomId: string) => (() => void) | null;
};

const titles: Record<UnassignStep['kind'], string> = { choose: texts.chooseTitle, confirm: texts.confirmTitle, done: texts.doneTitle, gone: texts.doneTitle };

/**
 * Spodní list vrácení přiřazení (#479; návrh ho nemá, ze sdílených komponent): výběr, když je
 * přiřazení víc, potvrzení s tím, co podle serveru už odešlo a co se zastaví, a nakonec co se opravdu stalo.
 */
export function UnassignSheet({ rooms, unassign, now, openRoom }: Props) {
  const { open, step, close } = unassign;

  return (
    <BottomSheet visible={open} title={titles[step.kind]} onClose={close}>
      <View style={styles.body}>
        {step.kind === 'choose' ? <Choice rooms={rooms} now={now} onChoose={unassign.choose} /> : null}
        {step.kind === 'confirm' ? <Confirmation step={step} unassign={unassign} now={now} /> : null}
        {step.kind === 'done' ? (
          <Finished lead={texts.after.lead(step.result.moved_count)} left={leftOf(step.result)} onOpenRoom={openRoom(step.result.room_id)} onClose={close}>
            <Facts facts={step.result} words={texts.after} now={now} />
          </Finished>
        ) : null}
        {step.kind === 'gone' ? <Finished lead={texts.gone} onOpenRoom={openRoom(step.roomId)} onClose={close} /> : null}
      </View>
    </BottomSheet>
  );
}

function Choice({ rooms, now, onChoose }: { rooms: readonly ReturnableRoom[]; now: Date; onChoose: (roomId: string) => void }) {
  return (
    <DividedRows look="widget">
      {rooms.map(({ id, assigned_at }) => (
        <ListRow key={id} title={assigned_at === null ? texts.assignedLongAgo : texts.assignedAt(messageTime(new Date(assigned_at), now))} hint={texts.chooseHint} onPress={() => onChoose(id)} />
      ))}
    </DividedRows>
  );
}

/** Potvrdit jde, až když je vidět náhled ze serveru; bez něj jen zkusit čtení znovu nebo odejít. */
function Confirmation({ step, unassign, now }: { step: Extract<UnassignStep, { kind: 'confirm' }>; unassign: UnassignState; now: Date }) {
  const { preview, failure, busy } = step;
  // Náhled dorazil a potvrdit už jde; čtečka by to jinak nepoznala.
  useAnnouncement(preview === null ? null : texts.before.lead(preview.moved_count));

  return (
    <>
      {preview === null ? null : (
        <>
          <Text style={styles.lead}>{texts.before.lead(preview.moved_count)}</Text>
          <Facts facts={preview} words={texts.before} now={now} />
          <Text style={styles.note}>{texts.before.ownMessages}</Text>
        </>
      )}
      {preview === null && failure === null ? <ActivityIndicator accessibilityLabel={texts.loading} color={colors.text.ink} /> : null}
      {failure === null ? null : <InfoStrip kind="warning" message={failure} />}
      <View style={styles.actions}>
        {preview === null && failure !== null ? <Button label={texts.retry} onPress={unassign.retry} /> : <Button label={texts.confirm} busy={busy} disabled={preview === null} onPress={unassign.confirm} />}
        <Button label={texts.cancel} variant="secondary" disabled={busy} onPress={unassign.close} />
      </View>
    </>
  );
}

/** Co po vrácení odešlo a možná odešlo, jednou větou pro čtečku; nic, když nic. */
function leftOf({ sent_messages: sent, possibly_sent_messages: possiblySent }: Unassignment): string {
  const part = (title: string, messages: readonly RoomMessage[]) => (messages.length === 0 ? [] : [title, ...messages.map(({ body }) => body)]);

  return [...part(texts.after.sent, sent), ...part(texts.after.possiblySent, possiblySent)].join(' ');
}

type FinishedProps = { lead: string; left?: string; onOpenRoom: (() => void) | null; onClose: () => void; children?: ReactNode };

function Finished({ lead, left = '', onOpenRoom, onClose, children }: FinishedProps) {
  useAnnouncement(`${lead} ${left}`.trim());

  return (
    <>
      <Text style={styles.lead}>{lead}</Text>
      {children}
      <View style={styles.actions}>
        <Button label={texts.dismiss} onPress={onClose} />
        {onOpenRoom === null ? null : (
          <Button
            label={texts.openReturned}
            variant="secondary"
            onPress={() => {
              onClose();
              onOpenRoom();
            }}
          />
        )}
      </View>
    </>
  );
}

type AssistantWords = (assistant: Assistant) => string;
type FactWords = { readonly sent: string; readonly possiblySent: string; readonly withdrawn: AssistantWords; readonly nothingSent?: string; readonly nothingWithdrawn?: AssistantWords };

/** Zprávy ze serveru pod nadpisy: co odešlo, co možná odešlo a co se zastaví (zastavilo). */
function Facts({ facts, words, now }: { facts: Unassignment; words: FactWords; now: Date }) {
  const { sent_messages: sent, possibly_sent_messages: possiblySent, withdrawn_messages: withdrawn } = facts;
  const assistant = useAssistant();

  return (
    <>
      <Messages title={words.sent} messages={sent} now={now} />
      <Messages title={words.possiblySent} messages={possiblySent} now={now} />
      {words.nothingSent !== undefined && sent.length + possiblySent.length === 0 ? <Text style={styles.note}>{words.nothingSent}</Text> : null}
      <Messages title={words.withdrawn(assistant)} messages={withdrawn} now={now} />
      {words.nothingWithdrawn !== undefined && withdrawn.length === 0 ? <Text style={styles.note}>{words.nothingWithdrawn(assistant)}</Text> : null}
    </>
  );
}

function Messages({ title, messages, now }: { title: string; messages: readonly RoomMessage[]; now: Date }) {
  if (messages.length === 0) return null;

  return (
    <View style={styles.messages}>
      <Text accessibilityRole="header" style={styles.section}>
        {title}
      </Text>
      {messages.map(({ id, body, created_at }) => (
        <Text key={id} style={styles.message}>{`${messageTime(new Date(created_at), now)} · ${body}`}</Text>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  lead: { ...typography.callout, ...textColorStyle(colors.text.ink) },
  note: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
  messages: { gap: spacing.xs },
  section: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink) },
  message: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
  actions: { gap: spacing.s },
});
