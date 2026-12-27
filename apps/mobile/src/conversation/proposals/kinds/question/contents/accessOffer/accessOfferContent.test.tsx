import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import type { AccessKind, AccessOutcome } from '@/access/AccessKind';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, faceOf, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice, ProposalTarget } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { tomasAssistant } from '@/testSupport/fakeServer';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/** Druhy přístupu, které telefon z karty povolí: zkouška si je podstrčí; `outcome` je odpověď systému. */
const phone = vi.hoisted(() => ({ installed: true, outcome: 'granted' as 'granted' | 'denied' | 'crash', asked: 0 }));
vi.mock('@/account/accessGrants/kinds/accessKinds', () => {
  const calendar: AccessKind = {
    available: () => phone.installed,
    request: async (): Promise<AccessOutcome> => {
      phone.asked++;
      if (phone.outcome === 'crash') throw new Error('Native module exploded');

      return phone.outcome;
    },
  };

  return { accessKindOf: (name: string) => (name === 'calendar' ? { permission: calendar } : name === 'notifications' ? { permission: calendar, denied: () => 'Telefon oznámení nepovolil, takže ti žádná nepřijdou.' } : undefined) };
});

beforeEach(() => {
  resetNativeSystem();
  Object.assign(phone, { installed: true, outcome: 'granted', asked: 0 });
});
afterEach(unmountAll);

const SEES = 'Bára uvidí jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidí.';

const offer = (access = 'calendar', options: readonly string[] = ['allow', 'not_now']): OpenProposal => ({
  id: 'p-access',
  type: 'question',
  status: 'pending',
  payload: { kind: 'access_offer', access, text: 'Termíny pak domluvím jen do volna.', sees: SEES },
  appointments: [],
  answer_options: options.map((option) => ({ option })),
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-12-20T09:00:00Z',
  room_id: null,
  turn_id: null,
});

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const show = (proposal: OpenProposal = offer(), state = idle, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const choiceOf = (label: string, proposal: OpenProposal = offer()) => {
  const face = faceOf(proposal);
  const choice = [face?.approval, ...(face?.replies ?? [])].find((each) => each?.label === label);
  if (!choice) throw new Error(`Volba ${label} chybí.`);

  return choice;
};

const target = () => {
  const answer = vi.fn<ProposalTarget['answer']>(async () => undefined);

  return { answer, target: { answer, confirmCancel: async () => undefined } satisfies ProposalTarget };
};

it('nabídka kalendáře: věta, co uvidí, a tlačítka Povolit a Teď ne pro čtečku', async () => {
  const card = await show();

  expect(textsOf(card)).toEqual(['Termíny pak domluvím jen do volna.', SEES, 'Povolit', 'Teď ne']);
  for (const label of ['Povolit', 'Teď ne']) expect(buttonNamed(card, label)?.props.accessibilityRole).toBe('button');
});

it('ťuknutí na Povolit vybere volbu Povolit, Teď ne volbu Teď ne', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(offer(), idle, onChoose);

  await tap(buttonNamed(card, 'Povolit'));
  await tap(buttonNamed(card, 'Teď ne'));

  expect(onChoose.mock.calls.map(([, choice]) => choice.label)).toEqual(['Povolit', 'Teď ne']);
});

it('systém povolí: žádost o oprávnění je před odesláním a na server jde udělení', async () => {
  const { answer, target: server } = target();
  answer.mockImplementation(async () => void expect(phone.asked).toBe(1));

  await choiceOf('Povolit').send(server, 'key-1' as never);

  expect(answer).toHaveBeenCalledExactlyOnceWith({ option: 'allow' }, 'key-1');
});

it('systém odmítne: na server nic nejde a ťuknutí řekne proč', async () => {
  phone.outcome = 'denied';
  const { answer, target: server } = target();

  await expect(choiceOf('Povolit').send(server, 'key-1' as never)).rejects.toThrow(proposalTexts.accessOffer.denied(defaultAssistant));

  expect(answer).not.toHaveBeenCalled();
});

it('nativní chyba při žádosti se ukáže jako zamítnutí česky, surový text jen v logu', async () => {
  phone.outcome = 'crash';
  const log = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
  const { answer, target: server } = target();

  await expect(choiceOf('Povolit').send(server, 'key-1' as never)).rejects.toThrow(proposalTexts.accessOffer.denied(defaultAssistant));

  expect(answer).not.toHaveBeenCalled();
  expect(log).toHaveBeenCalledOnce();
});

it('Teď ne o oprávnění nežádá a jde rovnou na server', async () => {
  const { answer, target: server } = target();

  await choiceOf('Teď ne').send(server, 'key-1' as never);

  expect(phone.asked).toBe(0);
  expect(answer).toHaveBeenCalledExactlyOnceWith({ option: 'not_now' }, 'key-1');
});

it('po odmítnutí systémem karta ukáže hlášení a odkaz do nastavení telefonu', async () => {
  const openSettings = vi.spyOn(Linking, 'openSettings').mockResolvedValue(undefined);
  const card = await show(offer(), { ...idle, failure: proposalTexts.accessOffer.denied(defaultAssistant) });

  expect(textsOf(card)).toContain(proposalTexts.accessOffer.denied(defaultAssistant));
  expect(buttonNamed(card, 'Otevřít nastavení')?.props.accessibilityRole).toBe('button');
  await tap(buttonNamed(card, 'Otevřít nastavení'));

  expect(openSettings).toHaveBeenCalledOnce();
});

it('jiná chyba (výpadek spojení) odkaz do nastavení neukáže', async () => {
  const card = await show(offer(), { ...idle, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' });

  expect(buttonNamed(card, 'Otevřít nastavení')).toBeUndefined();
});

it('nastavení, které systém neotevře, nic nerozbije', async () => {
  vi.spyOn(Linking, 'openSettings').mockRejectedValue(new Error('nejde'));
  const card = await show(offer(), { ...idle, failure: proposalTexts.accessOffer.denied(defaultAssistant) });

  await tap(buttonNamed(card, 'Otevřít nastavení'));

  expect(buttonNamed(card, 'Otevřít nastavení')).toBeDefined();
});

it('sestavení bez nativního modulu Povolit nenabídne a nic nespadne', async () => {
  phone.installed = false;
  const card = await show();

  expect(textsOf(card)).toEqual(['Termíny pak domluvím jen do volna.', SEES, 'Teď ne']);
  expect(buttonNamed(card, 'Povolit')).toBeUndefined();
});

it('druh, který telefon z karty nepovolí (přesměrování hovorů), nabízí jen Teď ne, i když server pošle Povolit', async () => {
  const card = await show(offer('call_forwarding'));

  expect(textsOf(card)).toEqual(['Termíny pak domluvím jen do volna.', SEES, 'Teď ne']);
});

it('po zamítnutí systémem mluví karta o parťákovi jeho jménem (#457)', () => {
  expect(faceOf(offer(), null, tomasAssistant)?.failureAction?.message).toBe('Telefon oprávnění nedal, takže Tomášovi přístup zatím dát nemůžu. Povolit ho můžeš v nastavení telefonu.');
});

it('odmítnutá oznámení mají na kartě vlastní vysvětlení s cestou do nastavení a nic nepošlou', async () => {
  phone.outcome = 'denied';
  const { answer, target: server } = target();
  await expect(choiceOf('Povolit', offer('notifications')).send(server, 'key-1' as never)).rejects.toThrow('Telefon oznámení nepovolil, takže ti žádná nepřijdou.');
  expect(answer).not.toHaveBeenCalled();

  const card = await show(offer('notifications'), { ...idle, failure: 'Telefon oznámení nepovolil, takže ti žádná nepřijdou.' });
  expect(buttonNamed(card, 'Otevřít nastavení')).toBeDefined();
});
