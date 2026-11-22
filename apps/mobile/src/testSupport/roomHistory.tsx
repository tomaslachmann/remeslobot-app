import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { createQueryClient } from '@/query/createQueryClient';
import { useRoomHistoryOf, type RoomHistory } from '@/room/history/useRoomHistory';
import { ROOM_PAGE, type MessagesQuery, type Room, type RoomMessage, type RoomSource } from '@/room/history/roomSource';
import { renderNative, unmountAll } from './renderNative';
import { settle } from './roomScreen';

/**
 * Harness historie místnosti (`useRoomHistoryOf`) nad zdrojem, jehož čtení zpráv test pouští ručně
 * (`answer`, `fail`); hlavička, zápis i vrácení odpoví hned. `vi.mock` a `setUpRoomScreen` si
 * nastaví testy samy.
 */

const person = { author_person_id: null, author_name: null, author_short_name: null, author_identifier: null };
export const shown = (id: string): RoomMessage => ({ id, author_kind: 'tradesman', ...person, channel: 'sms', body: id, job_id: null, status: 'sent', undo_until: null, created_at: '2026-11-04T15:00:00.000000Z' });
export const key = { 'Idempotency-Key': 'key' };
export const page = (...ids: string[]) => ids.map(shown);
export const fullPageEndingWith = (first: string, prefix = 'p') => [shown(first), ...Array.from({ length: ROOM_PAGE - 1 }, (_, index) => shown(`${prefix}${index}`))];

type Read = { readonly query: MessagesQuery; readonly resolve: (messages: readonly RoomMessage[]) => void; readonly reject: (failure: unknown) => void };

export async function roomHistory(jobId: string | null = null) {
  const reads: Read[] = [];
  /** Nabídka kanálů v hlavičce a neúspěch, kterým čtení hlavičky skončí (`null` = projde). */
  const offer = { channels: [] as string[], failure: null as unknown };
  /** Stav, se kterým server zprávu po „Vrátit“ vrátí. */
  const undoing = { status: 'undone' as RoomMessage['status'] };
  const room = (): Room => ({ id: 'room', person: null, jobs: [], channels: offer.channels, reply_channel: null, reply_mode: null });
  const source: RoomSource = {
    room: async () => (offer.failure === null ? room() : Promise.reject(offer.failure)),
    messages: (query) => new Promise((resolve, reject) => reads.push({ query, resolve, reject })),
    write: async ({ text }) => shown(text),
    undo: async (id) => ({ ...shown(id), status: undoing.status }),
  };
  const probe: { current: ReturnType<typeof useRoomHistoryOf> | null } = { current: null };
  function Probe({ shownJob }: { shownJob: string | null }) {
    probe.current = useRoomHistoryOf(source, ['room-test'], shownJob);

    return null;
  }
  const client = createQueryClient();
  const open = async (shownJob: string | null) => {
    await renderNative(
      <QueryClientProvider client={client}>
        <Probe shownJob={shownJob} />
      </QueryClientProvider>,
    );
    await settle();
  };
  await open(jobId);

  const state = () => {
    if (probe.current === null) throw new Error('Historie se nevykreslila.');

    return probe.current.state;
  };

  return {
    reads,
    offer,
    undoing,
    state,
    ids: () => state().messages?.map(({ id }) => id),
    /** Zavolá akci historie a počká, až se překreslí. */
    run: async <Result,>(action: (history: RoomHistory) => Result): Promise<Awaited<Result>> => {
      let result: Awaited<Result> | undefined;
      await act(async () => {
        if (probe.current === null) throw new Error('Historie se nevykreslila.');
        result = await action(probe.current.history);
      });
      await settle();

      return result as Awaited<Result>;
    },
    /** Pustí nejstarší čekající čtení zpráv s `messages`. */
    answer: async (messages: readonly RoomMessage[]) => {
      await act(async () => reads.shift()?.resolve(messages));
      await settle();
    },
    /** Shodí nejstarší čekající čtení zpráv. */
    fail: async (failure: unknown) => {
      await act(async () => reads.shift()?.reject(failure));
      await settle();
    },
    /** Odejde z místnosti a otevře ji znovu zúženou na `shownJob`; cache dotazů zůstává jako v aplikaci. */
    reopen: async (shownJob: string | null) => {
      await unmountAll();
      await open(shownJob);
    },
    setOnline: async (online: boolean) => {
      await act(async () => onlineManager.setOnline(online));
      await settle();
    },
  };
}

/** Historie po prvním načtení `first`. */
export async function openedWith(first: readonly RoomMessage[], jobId: string | null = null) {
  const context = await roomHistory(jobId);
  await context.answer(first);

  return context;
}
