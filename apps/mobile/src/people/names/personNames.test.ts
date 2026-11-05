import { expect, it } from 'vitest';
import { fullName, shortName } from './personNames';

const horakova = { name: 'Jana Horáková', short_name: 'Horáková', identifier: '+420 777 123 456' };

it('člověk s tvary od modelu: nadpis celým jménem, řeč krátkým', () => {
  expect(fullName(horakova)).toBe('Jana Horáková');
  expect(shortName(horakova)).toBe('Horáková');
});

it('bez tvarů od modelu se ukáže svým jménem, nic se neodvozuje', () => {
  const person = { ...horakova, short_name: null };

  expect(fullName(person)).toBe('Jana Horáková');
  expect(shortName(person)).toBe('Jana Horáková');
});

it('člověk bez jména se ukáže identifikátorem', () => {
  const person = { name: null, short_name: null, identifier: 'jana@example.cz' };

  expect(fullName(person)).toBe('jana@example.cz');
  expect(shortName(person)).toBe('jana@example.cz');
});

it('bez člověka nebo bez čehokoli k ukázání je to skryté číslo', () => {
  expect(fullName(null)).toBe('Skryté číslo');
  expect(shortName({ name: null, short_name: null, identifier: null })).toBe('Skryté číslo');
});
