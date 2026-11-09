import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { proposalKinds as kinds } from '@/testSupport/proposalKinds';
import { buttonNamed, renderNative, tap, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from './conversationProposals';
import type { OpenProposal } from './proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const person = { id: 'person-1', name: 'Karel Novák', short_name: null, initial: null, name_forms: null, identifier: null };
const withContacts = (proposal: OpenProposal, unverified_contacts?: { type: string; value: string }[]): OpenProposal => ({ ...proposal, customer: { ...person, ...(unverified_contacts ? { unverified_contacts } : {}) } });
const show = (proposal: OpenProposal) => renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);
const PHONE = '+420 777 123 456 (neověřené)';

it.each(kinds)('%s: ťuknutí na neověřený telefon otevře volání', async (_kind, proposal) => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const card = await show(withContacts(proposal('r-7'), [{ type: 'phone', value: '+420 777 123 456' }]));

  await tap(buttonNamed(card, PHONE));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('tel:+420777123456');
});

it('e-mail otevře poštu, druh, který aplikace nezná, tlačítko nemá', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const card = await show(withContacts(kinds[0][1]('r-7'), [{ type: 'email', value: 'karel@example.cz' }, { type: 'fax', value: '123' }]));

  await tap(buttonNamed(card, 'karel@example.cz (neověřené)'));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('mailto:karel@example.cz');
  expect(buttonNamed(card, '123 (neověřené)')).toBeUndefined();
});

it.each([
  ['?subject=Faktura&body=Zaplat&to=x@evil.cz', 'mailto:%3Fsubject%3DFaktura%26body%3DZaplat%26to%3Dx@evil.cz'],
  ['karel?bcc=evil@example.cz', 'mailto:karel%3Fbcc%3Devil@example.cz'],
  ['?attach=/etc/passwd&to=x@evil.cz', 'mailto:%3Fattach%3D%2Fetc%2Fpasswd%26to%3Dx@evil.cz'],
])('e-mail %s nepřidá do konceptu nic navíc', async (value, href) => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const card = await show(withContacts(kinds[0][1]('r-7'), [{ type: 'email', value }]));

  await tap(buttonNamed(card, `${value} (neověřené)`));

  expect(openURL).toHaveBeenCalledExactlyOnceWith(href);
});

it('bez uvedeného kontaktu tlačítko není', async () => {
  const card = await show(withContacts(kinds[0][1]('r-7')));

  expect(buttonNamed(card, PHONE)).toBeUndefined();
});
