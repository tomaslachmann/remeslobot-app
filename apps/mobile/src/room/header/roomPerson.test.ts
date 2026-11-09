import { expect, it } from 'vitest';
import type { Room } from '@/room/history/roomSource';
import { roomContext } from './roomPerson';

const person = { id: 'person-1', name: 'Karel Novák', short_name: 'Novák', initial: 'N', name_forms: null, identifier: null };
const room = (extra: object): Room => ({ id: 'room-1', person: { ...person, ...extra }, jobs: [], channels: ['storefront'], reply_channel: 'storefront' });

it('bez kontaktu zůstane řádka, jak byla', () => {
  expect(roomContext(room({}), null)).toBe('Místnost · Novák vidí tvoje i Bářiny zprávy');
});

it('kontakt, který zákazník uvedl sám, je i s označením na řádce pod jménem', () => {
  expect(roomContext(room({ unverified_contacts: [{ type: 'phone', value: '+420 777 123 456' }] }), null)).toBe('Místnost · Novák vidí tvoje i Bářiny zprávy · +420 777 123 456 (neověřené)');
});
