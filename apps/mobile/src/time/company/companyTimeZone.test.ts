import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { customerMessageCard } from '@/conversation/proposals/customer/message/customerMessageCard';
import { assignmentReport } from '@/room/assignment/assignmentReport';
import { messageTime } from '@/room/messages/time/messageTime';
import { Session } from '@/session/Session';
import { fakeServer, me, memoryStore } from '@/testSupport/fakeServer';

/** Středa 4. 11. 2026 15:00 UTC: v Aucklandu čtvrtek 4:00, v Los Angeles středa 7:00. Aspoň jedno z pásem není pásmo telefonu. */
const now = new Date('2026-11-04T15:00:00Z');
const sent = '2026-11-04T10:00:00Z';

/** Sezení přihlášené do firmy v pásmu `timezone`; server odpovídá na `/me` a na odhlášení. */
async function signedInTo(timezone: string): Promise<Session> {
  const body = { ...me, companies: me.companies.map((company) => ({ ...company, timezone })) };
  const server = fakeServer((request) => (request.method === 'DELETE' ? { status: 204 } : { status: 200, body }));
  const session = new Session(memoryStore({ 'session.token': 't-1' }), server.api);
  await session.restore();

  return session;
}

beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(now);
});

afterEach(() => {
  vi.useRealTimers();
});

it.each([
  ['Pacific/Auckland', 'st 23:00'],
  ['America/Los_Angeles', 'dnes 2:00'],
])('po přihlášení do firmy v pásmu %s je čas zprávy v místnosti, ve větě po přiřazení i na kartě předání v pásmu firmy', async (timezone, time) => {
  await signedInTo(timezone);

  const report = assignmentReport({ name: 'Jana Horáková', result: { room_id: 'room-1', person_id: 'person-1', moved_count: 1, unanswered_messages: [{ id: 'm-1', author_kind: 'customer', author_person_id: null, author_name: 'Jana Horáková', author_short_name: null, author_identifier: null, channel: 'sms', body: 'Dobrý den.', job_id: null, status: null, undo_until: null, created_at: sent }] } }, now);
  const card = customerMessageCard({ customer: 'Jana Horáková', text: 'Dobrý den.', truncated: false, channel: 'sms', received_at: sent }, null);

  expect(messageTime(new Date(sent), now)).toBe(time);
  expect(report.summary).toContain(time);
  expect(card.kind === 'card' ? card.content.header?.title : null).toContain(time);
});

it('po odhlášení platí zase pásmo telefonu', async () => {
  const session = await signedInTo('Pacific/Auckland');
  session.expire();
  await Promise.resolve();

  expect(messageTime(new Date(sent), now)).toBe(messageTime(new Date(sent), now, null));
});

it('uživatel bez firmy vidí časy v pásmu telefonu', async () => {
  await signedInTo('Pacific/Auckland');
  const server = fakeServer(() => ({ status: 200, body: { ...me, companies: [] } }));
  await new Session(memoryStore({ 'session.token': 't-2' }), server.api).restore();

  expect(messageTime(new Date(sent), now)).toBe(messageTime(new Date(sent), now, null));
});
