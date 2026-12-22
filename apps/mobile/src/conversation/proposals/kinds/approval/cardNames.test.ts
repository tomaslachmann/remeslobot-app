import { expect, it } from 'vitest';
import { cardLinesOf, vatCodes, type VatCode } from '@/conversation/proposals/lines/cardLines';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { stepReadersOf } from './appointment/steps/appointmentStep';
import { appointmentSteps } from './appointment/steps/appointmentSteps';
import { commandFacesOf } from './commandFace';

/* Jména příkazů a kroků karet a kódy sazeb bere mobil z výčtů kontraktu (#1979): překlep shodí kontrolu typů. */

it('registr obsahu příkazů nepustí jméno mimo výčet kontraktu, za běhu ale neznámý příkaz jen nenajde', () => {
  // @ts-expect-error překlep ve jménu příkazu shodí kontrolu typů
  commandFacesOf([['resend_mesage', () => ({})]]);
  const faces = commandFacesOf([['resend_message', () => ({ sentence: 'Poslat znovu?' })]]);

  expect(faces.get('resend_message')?.({}, null, defaultAssistant)).toEqual({ sentence: 'Poslat znovu?' });
  expect(faces.get('command_from_newer_server')).toBeUndefined();
});

it('registr kroků řetězu nepustí jméno mimo výčet kontraktu, za běhu ale neznámý krok jen nenajde', () => {
  // @ts-expect-error překlep ve jménu kroku shodí kontrolu typů
  stepReadersOf([['hold_for_custmer', () => ({})]]);

  expect([...appointmentSteps.keys()]).toEqual(['hold_for_customer', 'cancel_for_tradesman', 'propose_appointment_time', 'offered_time_message', 'ended_time_message']);
  expect(appointmentSteps.get('step_from_newer_server')).toBeUndefined();
});

it('karta nabízí základní a sníženou sazbu v tomto pořadí a kód mimo výčet kontraktu typ nepustí', () => {
  // @ts-expect-error překlep v kódu sazby shodí kontrolu typů
  const typo: VatCode = 'standart';

  expect(vatCodes).toEqual(['standard', 'reduced']);
  expect(vatCodes).not.toContain(typo);
});

it('kód sazby, který aplikace nezná (novější server), se při úpravě položek vrátí beze změny', () => {
  const line = { name: 'baterie', quantity: '2.000', unit: 'piece', unit_price: 140000, vat_code: 'second_reduced' };

  expect(cardLinesOf({ lines: [line] })).toEqual([line]);
});
