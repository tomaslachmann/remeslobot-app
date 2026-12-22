import { expect, it } from 'vitest';
import type { DrawerStep } from '../useSteps';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { Speakers } from '../stepLogTexts';
import { stepState } from './stepStates';

/** Kdo čte (účet bez rodu) a parťák firmy s výchozím jménem. */
const bara: Speakers = { reader: null, assistant: defaultAssistant };

/** Krok nákladu jen s tím, co řádek čte; zbytek kroku stav nenese. */
const costStep = (change: string, fields: { undoable: boolean; cancelled: boolean }): DrawerStep =>
  ({ id: 's-1', kind: 'did', command: null, command_outcome: null, proposal: null, message: null, change, undoable: fields.undoable, cost: { id: 'c-1', text: '2 000 Kč', cancelled: fields.cancelled } }) as unknown as DrawerStep;

it('doložení účtenky, které už u nákladu není, řekne stav účtenky, i když je náklad zrušený (#1549)', () => {
  expect(stepState(costStep('cost_receipt_attached', { undoable: false, cancelled: true }), bara).origin).toBe('účtenka je teď od nákladu odpojená');
  expect(stepState(costStep('cost_receipt_attached', { undoable: false, cancelled: false }), bara).origin).toBe('účtenka je teď od nákladu odpojená');
});

it('doložení účtenky, která je pořád u nákladu, říká jen stav nákladu, když je jinak', () => {
  expect(stepState(costStep('cost_receipt_attached', { undoable: true, cancelled: true }), bara).origin).toBe('náklad je teď zrušený');
  expect(stepState(costStep('cost_receipt_attached', { undoable: true, cancelled: false }), bara).origin).toBe('udělala sama');
});

it('jiný krok nákladu o účtence nemluví, ani když ho nejde vrátit', () => {
  expect(stepState(costStep('cost_recorded', { undoable: false, cancelled: false }), bara).origin).toBe('udělala sama');
  expect(stepState(costStep('cost_recorded', { undoable: false, cancelled: true }), bara).origin).toBe('náklad je teď zrušený');
});
