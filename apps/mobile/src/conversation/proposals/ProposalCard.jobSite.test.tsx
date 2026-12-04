import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { proposalKinds as kinds } from '@/testSupport/proposalKinds';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from './conversationProposals';
import type { OpenProposal } from './proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const customer = { id: 'person-1', name: 'Karel Novák', short_name: null, initial: null, name_forms: null, identifier: null };
const withSites = (proposal: OpenProposal, job_sites?: OpenProposal['job_sites']): OpenProposal => ({ ...proposal, customer, ...(job_sites ? { job_sites } : {}) });
const show = (proposal: OpenProposal) => renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);
const UNVERIFIED = 'Koupelna: Dlouhá 12, Kolín (neověřená adresa)';
const SCHEDULED = 'Kuchyň: U Hřiště 3, Kutná Hora';
const OPEN_ROOM = 'Otevřít místnost';
const sites = [
  { id: 'job-1', title: 'Koupelna', site: { address: 'Dlouhá 12, Kolín', verified: false } },
  { id: 'job-2', title: 'Kuchyň', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } },
];

/** Otázka k termínu zakázky „Kuchyň“; místnost má jen zákazník, který už napsal. */
const appointmentRequest = (room_id: string | null): OpenProposal => ({
  id: 'p-request',
  type: 'question',
  status: 'pending',
  payload: { kind: 'appointment_request', appointment_id: 'a-3', version: 1 },
  appointments: [{ appointment_id: 'a-3', start: '2026-11-11T10:00:00+01:00', end: '2026-11-11T11:00:00+01:00', kind: 'survey', state: 'awaiting_tradesman', customer: 'Karel Novák', job: 'Kuchyň' }],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-08T09:00:00Z',
  room_id,
  turn_id: null,
  job_sites: [sites[1]],
});

it.each(kinds)('%s: karta řekne místa realizace, která dostala, neověřené s označením', async (_kind, proposal) => {
  const card = await show(withSites(proposal('r-7'), sites));

  expect(textsOf(card)).toContain(UNVERIFIED);
  expect(textsOf(card)).toContain(SCHEDULED);
});

// #886: adresa je tlačítko, ťuknutí otevře mapu s adresou té zakázky (i neověřenou); čtečka ho přečte i s označením.
it.each(kinds)('%s: ťuknutí na místo realizace otevře mapu s jeho adresou', async (_kind, proposal) => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const card = await show(withSites(proposal('r-7'), sites));

  await tap(buttonNamed(card, UNVERIFIED));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('https://maps.apple.com/?q=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
  expect(buttonNamed(card, UNVERIFIED)?.props.accessibilityHint).toBe('Otevře adresu v mapě');
  expect(textsOf(card).indexOf(UNVERIFIED)).toBeLessThan(textsOf(card).indexOf(OPEN_ROOM));
});

it('bez místa realizace karta adresu neříká', async () => {
  const card = await show(withSites(kinds[0][1]('r-7')));

  expect(textsOf(card).filter((text) => text.includes('adresa'))).toEqual([]);
});

it('karta s termínem řekne místo jeho zakázky nad volbou místnosti', async () => {
  const card = await show(appointmentRequest('r-7'));

  expect(textsOf(card)).toContain(SCHEDULED);
  expect(textsOf(card).indexOf(SCHEDULED)).toBeLessThan(textsOf(card).indexOf(OPEN_ROOM));
});

it('karta s termínem bez místnosti (`room_id: null`) místo zakázky řekne a volbu místnosti nemá', async () => {
  const card = await show(appointmentRequest(null));

  expect(textsOf(card)).toContain(SCHEDULED);
  expect(buttonNamed(card, OPEN_ROOM)).toBeUndefined();
  expect(textsOf(card)).not.toContain(OPEN_ROOM);
});
