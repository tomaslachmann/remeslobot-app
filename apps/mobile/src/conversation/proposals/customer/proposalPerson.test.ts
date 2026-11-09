import { expect, it } from 'vitest';
import { proposalPerson } from './proposalPerson';

const customer = { id: 'person-1', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' }, identifier: '+420603118427' };

it('známý zákazník: barva podle člověka, iniciála od modelu, krátké jméno a 4. pád', () => {
  expect(proposalPerson({ room_id: 'room-1', customer })).toEqual({ personId: 'person-1', initial: 'H', shown: 'Horáková', accusative: 'Horákovou' });
});

it('místnost bez člověka: barva podle místnosti, skryté číslo, bez iniciály a bez tvaru', () => {
  expect(proposalPerson({ room_id: 'room-1' })).toEqual({ personId: 'room-1', initial: '', shown: 'Skryté číslo', accusative: null });
});

it('člověk bez iniciály má prázdnou, aplikace si ji neodvozuje', () => {
  expect(proposalPerson({ room_id: 'room-1', customer: { ...customer, initial: null, name_forms: null } })).toMatchObject({ personId: 'person-1', initial: '', accusative: null });
});

it('jen identifikátor: ukáže se číslo', () => {
  expect(proposalPerson({ room_id: 'room-1', customer: { ...customer, name: null, short_name: null, initial: null, name_forms: null } })?.shown).toBe('+420603118427');
});

it('návrh bez místnosti nemá koho ukázat', () => {
  expect(proposalPerson({ room_id: null })).toBeNull();
});
