import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { proposalKinds as kinds } from '@/testSupport/proposalKinds';
import { readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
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
const sites = [
  { id: 'job-1', title: 'Koupelna', site: { address: 'Dlouhá 12, Kolín', verified: false } },
  { id: 'job-2', title: 'Kuchyň', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } },
];

it.each(kinds)('%s: karta řekne místo realizace poptávky, neověřené s označením', async (_kind, proposal) => {
  const card = await show(withSites(proposal('r-7'), sites));

  expect(textsOf(card)).toContain(UNVERIFIED);
  expect(textsOf(card)).toContain('Kuchyň: U Hřiště 3, Kutná Hora');
});

it('adresu přečte čtečka jako text, ne jako tlačítko', async () => {
  const card = await show(withSites(kinds[0][1]('r-7'), sites));
  const buttons = readableOf(card).filter((node) => node.props.accessibilityRole === 'button');

  expect(buttons.map((node) => node.props.accessibilityLabel)).not.toContain(UNVERIFIED);
  expect(textsOf(card).indexOf(UNVERIFIED)).toBeLessThan(textsOf(card).indexOf('Otevřít místnost'));
});

it('bez místa realizace karta adresu neříká', async () => {
  const card = await show(withSites(kinds[0][1]('r-7')));

  expect(textsOf(card).filter((text) => text.includes('adresa'))).toEqual([]);
});
