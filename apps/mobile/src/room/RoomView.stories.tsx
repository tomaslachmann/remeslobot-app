import type { Meta, StoryObj } from '@storybook/react-native';
import { QueryClientProvider } from '@tanstack/react-query';
import { useState } from 'react';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { memoryAssignment } from './assignment/stories/assignmentSamples';
import type { UnassignSource } from './assignment/unassign/unassignSource';
import { useRoomUnassign } from './assignment/unassign/useRoomUnassign';
import { useRoomAssignment } from './assignment/useRoomAssignment';
import { useRoomComposer } from './composer/useRoomComposer';
import { useRoomHistoryOf } from './history/useRoomHistory';
import type { Room, RoomMessage, RoomSource } from './history/roomSource';
import type { ReplyModeSource } from './replyMode/replyModeSource';
import { useRoomReplyMode } from './replyMode/useRoomReplyMode';
import { RoomView } from './RoomView';

/**
 * Místnost se zákazníkem (17a) nad zprávami v paměti, bez serveru a navigace: filtr zakázek
 * jde přepínat ťuknutím a psaní i „Vrátit“ fungují v paměti. Dny a časy jsou vůči „teď“ jako
 * v návrhu (út 9:38, dnes 15:20).
 */
const horakova = '0192f0c1-7a3e-7000-8000-000000000003';
const [floor, bathroom] = ['job-floor', 'job-bathroom'];

const room: Room = {
  id: 'room-1',
  person: {
    id: horakova,
    name: 'Jana Horáková',
    short_name: 'Horáková',
    initial: 'H',
    name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
    identifier: '+420 777 123 456',
  },
  jobs: [
    { id: floor, title: 'Podlaha 2026', site: { address: 'Dlouhá 12, Kolín', verified: false } },
    { id: bathroom, title: 'Koupelna 2024', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } },
  ],
  channels: ['sms'],
  reply_channel: 'sms',
  reply_mode: 'normal',
};

/** Okamžik `daysAgo` dní před dneškem v `hour:minute`. */
function at(daysAgo: number, hour: number, minute: number): string {
  const day = new Date();
  day.setDate(day.getDate() - daysAgo);
  day.setHours(hour, minute, 0, 0);

  return day.toISOString();
}

const customer = { author_person_id: horakova, author_name: 'Jana Horáková', author_short_name: 'Horáková', author_identifier: '+420 777 123 456', status: null, undo_until: null };
const nobody = { author_person_id: null, author_name: null, author_short_name: null, author_identifier: null, status: 'sent', undo_until: null } as const;

const messages: readonly RoomMessage[] = [
  { id: 'm1', author_kind: 'customer', ...customer, channel: 'storefront', body: 'Dobrý den, šedý vinyl by šel i do chodby?', job_id: floor, created_at: at(1, 9, 38) },
  { id: 'm2', author_kind: 'assistant', ...nobody, channel: 'storefront', body: 'Dobrý den, ano. Chodbu pan Hájek doměří v sobotu a cenu doplní do nabídky.', job_id: floor, created_at: at(1, 9, 41) },
  { id: 'm3', author_kind: 'tradesman', ...nobody, channel: 'sms', body: 'V sobotu jsem tam v 8.', job_id: floor, created_at: at(1, 12, 10) },
  { id: 'm4', author_kind: 'customer', ...customer, channel: 'sms', body: 'Super. A dala by se udělat i dlažba v koupelně?', job_id: bathroom, created_at: at(0, 15, 20) },
  { id: 'm5', author_kind: 'customer', ...customer, channel: 'email', body: 'Posílám fotku koupelny.', job_id: bathroom, created_at: at(0, 15, 24) },
];

/** Odchozí zprávy, které k Horákové nedošly, ještě neodešly nebo o nich nevíme (rozhodnutí manažera k #183). */
const statuses: readonly RoomMessage[] = [
  ...messages.slice(0, 2),
  { id: 's1', author_kind: 'tradesman', ...nobody, status: 'failed', channel: 'sms', body: 'V sobotu jsem tam v 8.', job_id: floor, created_at: at(1, 12, 10) },
  { id: 's2', author_kind: 'assistant', ...nobody, status: 'withdrawn', channel: 'sms', body: 'Posílám vám nabídku na koupelnu.', job_id: bathroom, created_at: at(0, 15, 30) },
  { id: 's3', author_kind: 'tradesman', ...nobody, status: 'queued', undo_until: at(0, 15, 41), channel: 'sms', body: 'Zítra se ozvu.', job_id: bathroom, created_at: at(0, 15, 40) },
  { id: 's4', author_kind: 'assistant', ...nobody, status: 'unknown', channel: 'sms', body: 'Potvrzuju sobotu v 8.', job_id: floor, created_at: at(0, 15, 45) },
];

/** Plná stránka (50 zpráv) za poslední týden: otevření musí stát dole u nejnovější. */
const fullPage: readonly RoomMessage[] = Array.from({ length: 50 }, (_, index) => {
  const sender = index % 2 === 0 ? { author_kind: 'customer' as const, ...customer } : { author_kind: 'tradesman' as const, ...nobody };

  return { id: `p${index + 1}`, ...sender, channel: 'sms', body: `Zpráva ${index + 1} z 50`, job_id: floor, created_at: at(Math.floor((49 - index) / 8), 8 + (index % 8), index) };
});

/** Místnost po hovoru ze skrytého čísla: bez člověka. */
const hiddenRoom: Room = { ...room, person: null, jobs: [], channels: [], reply_channel: null, reply_mode: null };

/** Člověk, který nemá jméno ani identifikátor, třeba po výmazu. */
const namelessRoom: Room = { ...hiddenRoom, person: { id: horakova, name: null, short_name: null, initial: null, name_forms: null, identifier: null } };

let written = 0;

/** Odeslaná zpráva ve tvaru historie: čeká minutu na vrácení, výloha odejde hned. */
const queued = (text: string, channel: string): RoomMessage => ({
  id: `w${++written}`,
  author_kind: 'tradesman',
  ...nobody,
  status: channel === 'storefront' ? 'sent' : 'queued',
  undo_until: channel === 'storefront' ? null : new Date(Date.now() + 60_000).toISOString(),
  channel,
  body: text,
  job_id: null,
  created_at: new Date().toISOString(),
});

const undone = (messageId: string): RoomMessage => ({ ...queued('Zítra se ozvu.', 'sms'), id: messageId, status: 'undone', undo_until: null });

const memory = (shown: readonly RoomMessage[], shownRoom: Room = room): RoomSource => ({
  room: async () => shownRoom,
  messages: async ({ jobId }) => shown.filter((message) => jobId === null || message.job_id === jobId),
  write: async ({ text, channel }) => queued(text, channel),
  undo: async (messageId) => undone(messageId),
});

/** „Vrátit“ u nového pokusu po neznámém doručení: zpráva zůstane v historii jako „neznámá“ (#1055). */
const returnsToUnknown = (shown: readonly RoomMessage[]): RoomSource => ({ ...memory(shown), undo: async (messageId) => ({ ...undone(messageId), status: 'unknown' }) });

const offline: RoomSource = { ...memory([]), messages: async () => Promise.reject(networkFailure) };

/** Odeslání bez signálu: chyba, text zůstane v poli. */
const sendsOffline: RoomSource = { ...memory(messages), write: async () => Promise.reject(networkFailure) };

/** Zpráva čeká a dá se vrátit ještě deset minut, ať je na ni v příběhu čas. */
const waiting: readonly RoomMessage[] = [...messages, { id: 'q1', author_kind: 'tradesman', ...nobody, status: 'queued', undo_until: new Date(Date.now() + 600_000).toISOString(), channel: 'sms', body: 'Zítra se ozvu.', job_id: null, created_at: at(0, 15, 40) }];

const newKey = () => `story-key-${Date.now()}-${Math.random()}`;

/** Místnost a přepnutí „Mluvím jen já“ nad jedním režimem v paměti: po přepnutí ho nese i nově načtená místnost (#184). */
function withMode(start: NonNullable<Room['reply_mode']>): { source: RoomSource; changeMode: ReplyModeSource } {
  let mode = start;
  const shown = (): Room => ({ ...room, reply_mode: mode });

  return {
    source: { ...memory(messages), room: async () => shown() },
    changeMode: async (next) => {
      mode = next;

      return shown();
    },
  };
}

/** Přepnutí režimu bez signálu: chyba nad přepínačem, režim zůstane. */
const modeOffline: ReplyModeSource = async () => Promise.reject(networkFailure);

/** `changeMode`: přepnutí „Mluvím jen já“; bez něj ho příběh přepne jen v odpovědi. */
type Props = { source: RoomSource; jobId: string | null; changeMode?: ReplyModeSource };

const answersMode: ReplyModeSource = async (mode) => ({ ...room, reply_mode: mode });

const nothingSent = async (roomId: string) => ({ room_id: roomId, target_room_id: room.id, moved_count: 2, sent_messages: [], possibly_sent_messages: [], withdrawn_messages: [] });

/** Vrácení přiřazení v paměti (#479); stavy listu mají vlastní příběhy. */
const unassignSource: UnassignSource = { preview: nothingSent, unassign: nothingSent };

const storyRoom = ['story-room'];

function RoomWithHistory({ source, jobId, changeMode = answersMode }: Props) {
  const { state, history } = useRoomHistoryOf(source, storyRoom, jobId);
  const [now] = useState(() => new Date());
  const composer = useRoomComposer(history, state.room, newKey);
  const [assignmentSource] = useState(() => memoryAssignment());
  const assignment = useRoomAssignment(assignmentSource, newKey, history.refreshRoom);
  const unassign = useRoomUnassign(unassignSource, newKey, history.refreshRoom);
  const replyMode = useRoomReplyMode(state.room, changeMode, newKey, history.refreshRoom);

  return <RoomView state={state} composer={composer} assignment={assignment} unassign={unassign} replyMode={replyMode} now={now} onBack={() => undefined} onNarrow={history.narrow} onOlder={() => undefined} onRetry={history.retry} openRoom={() => () => undefined} />;
}

/** Každý příběh má vlastní cache, ať si příběhy historii nepůjčují. */
function Room17(props: Props) {
  const [client] = useState(createQueryClient);

  return (
    <QueryClientProvider client={client}>
      <RoomWithHistory {...props} />
    </QueryClientProvider>
  );
}

const meta = {
  title: 'Obrazovky/Místnost',
  component: Room17,
  parameters: { layout: 'fullscreen' },
  args: { source: memory(messages), jobId: null },
} satisfies Meta<typeof Room17>;

export default meta;

type Story = StoryObj<typeof meta>;

/** 17a: celá historie napříč zakázkami a kanály. */
export const Vsechno: Story = { name: 'Rozhovor tří · všechno' };

/** Zúžená na zakázku, jak ji otevře „Do místnosti“ u zakázky (25b). */
export const Zuzeno: Story = { name: 'Zúženo na Podlaha 2026', args: { jobId: floor } };

/** Odchozí zprávy se stavem: Nedoručeno, Neodešlo, Čeká na odeslání a Nevím, jestli došla. */
export const Stavy: Story = { name: 'Stavy zpráv', args: { source: memory(statuses) } };

/** Plná stránka 50 zpráv: po otevření stojí dole u „Zpráva 50 z 50“. */
export const PlnaStranka: Story = { name: 'Plná stránka', args: { source: memory(fullPage) } };

/** Místnost s přiřazením, které jde vrátit (#479): „Vrátit přiřazení“ pod hlavičkou. */
export const Prirazena: Story = { name: 'S přiřazením k vrácení', args: { source: memory(messages, { ...room, assigned_rooms: [{ id: 'story-returnable', assigned_at: at(0, 9, 38) }] }) } };

/** Místnost, ve které se ještě nic nenapsalo. */
export const Prazdna: Story = { name: 'Prázdná', args: { source: memory([]) } };

/** Hovor ze skrytého čísla: volající zprávy nevidí a člověk v místnosti není; „Přiřadit člověka“ přiřadí v paměti (#477). */
export const SkryteCislo: Story = {
  name: 'Skryté číslo',
  args: { source: memory([{ id: 'h1', author_kind: 'customer', ...nobody, status: null, channel: 'phone', body: 'Vzkaz: ozvěte se.', job_id: null, created_at: at(0, 10, 5) }], hiddenRoom) },
};

/** Člověk bez jména i identifikátoru. */
export const BezJmena: Story = {
  name: 'Bez jména',
  args: { source: memory([{ id: 'n1', author_kind: 'customer', ...nobody, author_person_id: horakova, status: null, channel: 'sms', body: 'Dobrý den.', job_id: null, created_at: at(0, 10, 5) }], namelessRoom) },
};

/** Píšu sám (17b) se dvěma kanály: čip otevře nabídku, předvybraný je ten, kudy psala naposledy. */
export const DvaKanaly: Story = { name: 'Psaní · dva kanály', args: { source: memory(messages, { ...room, channels: ['sms', 'email'], reply_channel: 'sms' }) } };

/** Nabídka bez předvolby: odeslat jde, až když řemeslník kanál zvolí. */
export const BezPredvolby: Story = { name: 'Psaní · kanál nezvolený', args: { source: memory(messages, { ...room, channels: ['sms', 'email'], reply_channel: null }) } };

/** První zpráva člověku, který nikdy nepsal: podpis pod polem je součást zprávy a při odeslání se připojí (#1591). */
export const PodpisPrvniZpravy: Story = { name: 'Psaní · podpis první zprávy', args: { source: memory([], { ...room, sign_off: 'Jan Hájek, Hájek podlahy' }) } };

/** Není kudy napsat: místo pole věta proč. */
export const NeniKudy: Story = { name: 'Psaní · není kudy', args: { source: memory(messages, { ...room, channels: [], reply_channel: null }) } };

/** Odeslání bez signálu: proužek a text zůstane v poli. */
export const OdeslaniBezSignalu: Story = { name: 'Psaní · bez signálu', args: { source: sendsOffline } };

/** Čekající zpráva s „Vrátit“. */
export const Vratit: Story = { name: 'Vrátit', args: { source: memory(waiting) } };

/** „Vrátit“ nového pokusu po neznámém doručení: zpráva zůstane s „Nevím, jestli došla“, text se do pole nevrátí. */
export const VratitNeznamy: Story = { name: 'Vrátit · nový pokus po neznámém', args: { source: returnsToUnknown(waiting) } };

/** Bez signálu (27d): historie nepřišla, proužek a „Zkusit znovu“. */
export const BezSignalu: Story = { name: 'Bez signálu', args: { source: offline } };

/** „Mluvím jen já“ (30d, #184): zapnutý přepínač s větou pod ním; ťuknutím jde vypnout a zase zapnout. */
export const MluvimJenJa: Story = { name: 'Mluvím jen já · zapnuto', args: withMode('silent') };

/** Vypnutý přepínač; ťuknutí ho zapne a ukáže větu. */
export const MluvimJenJaVypnuto: Story = { name: 'Mluvím jen já · vypnuto', args: withMode('normal') };

/** Přepnutí bez signálu: věta chyby nad přepínačem, režim zůstane. */
export const MluvimJenJaBezSignalu: Story = { name: 'Mluvím jen já · bez signálu', args: { changeMode: modeOffline } };
