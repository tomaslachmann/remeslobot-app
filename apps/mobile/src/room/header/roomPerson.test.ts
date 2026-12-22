import { expect, it } from 'vitest';
import type { Room } from '@/room/history/roomSource';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { roomContext, roomSite } from './roomPerson';

const person = { id: 'person-1', name: 'Karel Novák', short_name: 'Novák', initial: 'N', name_forms: null, identifier: null };
const room = (extra: object, jobs: Room['jobs'] = []): Room => ({ id: 'room-1', person: { ...person, ...extra }, jobs, channels: ['storefront'], reply_channel: 'storefront', reply_mode: 'normal' });

it('bez kontaktu zůstane řádka, jak byla', () => {
  expect(roomContext(room({}), null, defaultAssistant)).toBe('Místnost · Novák vidí tvoje i Bářiny zprávy');
});

it('kontakt, který zákazník uvedl sám, je i s označením na řádce pod jménem', () => {
  expect(roomContext(room({ unverified_contacts: [{ type: 'phone', value: '+420 777 123 456' }] }), null, defaultAssistant)).toBe('Místnost · Novák vidí tvoje i Bářiny zprávy · +420 777 123 456 (neověřené)');
});

const site = { address: 'Dlouhá 12, Kolín', verified: false };
const jobs = [{ id: 'job-1', title: 'Koupelna', site }, { id: 'job-2', title: 'Kuchyň' }];

it('zúžená zakázka řekne zakázku, místo realizace je zvlášť jako tlačítko na mapu (#886)', () => {
  expect(roomContext(room({}, jobs), 'job-1', defaultAssistant)).toBe('Místnost · zúženo na Koupelna');
  expect(roomSite(room({}, jobs), 'job-1')).toEqual({ label: 'Dlouhá 12, Kolín (neověřená adresa)', address: 'Dlouhá 12, Kolín' });
});

it('ověřená adresa je bez označení', () => {
  expect(roomSite(room({}, [{ ...jobs[0], site: { ...site, verified: true } }]), 'job-1')).toEqual({ label: 'Dlouhá 12, Kolín', address: 'Dlouhá 12, Kolín' });
});

it('zakázka bez místa realizace a celá místnost adresu nemají', () => {
  expect(roomContext(room({}, jobs), 'job-2', defaultAssistant)).toBe('Místnost · zúženo na Kuchyň');
  expect(roomSite(room({}, jobs), 'job-2')).toBeNull();
  expect(roomSite(room({}, jobs), null)).toBeNull();
});
