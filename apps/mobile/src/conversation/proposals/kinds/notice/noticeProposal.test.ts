import { expect, it } from 'vitest';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { notice } from '@/testSupport/proposalKinds';
import { noticeProposal } from './noticeProposal';

const noticeFor = (customer: object) => ({ ...notice('room-1'), customer }) as ProposalOf<'notice'>;
const customer = { id: 'person-1', name: 'Karel Novák', short_name: null, initial: null, name_forms: null, identifier: null };

it('oznámení bez kontaktu je jen věta', () => {
  expect(noticeProposal(noticeFor(customer))?.widget).toEqual({ kind: 'quiet', content: { text: 'Zákazník se znovu ozval.' } });
});

it('kontakt, který zákazník uvedl sám, je pod větou i s označením', () => {
  expect(noticeProposal(noticeFor({ ...customer, unverified_contact: 'karel@example.cz (neověřené)' }))?.widget).toEqual({ kind: 'quiet', content: { text: 'Zákazník se znovu ozval.\nkarel@example.cz (neověřené)' } });
});
