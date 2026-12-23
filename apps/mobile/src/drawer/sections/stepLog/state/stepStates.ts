import type { components } from '@remeslobot/contracts';
import { inGender } from '@/text/byGender';
import { forAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { stepKindOf, type StepForm } from '../kinds/stepKinds';
import { stepLogTexts as texts, type Speakers } from '../stepLogTexts';
import { stepWhy } from '../thinking/stepThinking';
import type { DrawerStep } from '../useSteps';

type OutboundStatus = components['schemas']['OutboundStatus'];
type CostChange = Extract<components['schemas']['StepChange'], `cost_${string}`>;
type StepMessage = NonNullable<DrawerStep['message']>;

/** Jak krok dopadl: podoba řádku a druhý řádek („schválil jsi ty“, „nakonec neposlala, protože…“). */
export type StepState = { readonly form: StepForm; readonly origin: string };

/** Proč dispečer zprávu stáhl, pro toho, kdo čte, o parťákovi firmy; důvod, který aplikace nezná, se neříká. */
function withdrawnBecause(reason: string | null, speakers: Speakers): string | null {
  const said = reason === null || !Object.hasOwn(texts.withdrawnBecause, reason) ? undefined : texts.withdrawnBecause[reason];

  return said === undefined ? null : said(speakers);
}

/**
 * Stav zprávy, kterou krok nese (stav z kontraktu); staženou zprávu (`withdrawn`) dispečer před
 * odesláním zastavil a důvod je v `status_reason`. Nový stav v kontraktu = nový záznam (typ to vynutí).
 */
const messageStates: { readonly [Status in OutboundStatus]: (speakers: Speakers, message: StepMessage) => string } = {
  ...texts.message,
  withdrawn: (speakers, { status_reason }) => texts.withdrawn(withdrawnBecause(status_reason, speakers), speakers.assistant),
};

const known = <T extends object>(registry: T, key: string | null | undefined): key is Extract<keyof T, string> => typeof key === 'string' && Object.hasOwn(registry, key);

/**
 * Krok se zprávou mluví o zprávě, i stažený: je to jeden krok se stavem, ne „zahodila“
 * (rozhodnutí manažera k #291). Stav, který aplikace nezná, nic neřekne a rozhodne druh kroku.
 */
const fromMessage = (message: DrawerStep['message'], speakers: Speakers): StepState | null =>
  message !== null && known(messageStates, message.status) ? { form: 'taken', origin: messageStates[message.status](speakers, message) } : null;

/** Příkaz, který neprošel (`command_outcome`): krok je zahozený a řádek řekne proč. */
function fromCommand(outcome: DrawerStep['command_outcome'], assistant: Assistant): StepState | null {
  const reason = known(texts.outcome, outcome) ? texts.outcome[outcome] : null;

  return reason === null ? null : { form: 'discarded', origin: forAssistant(reason, assistant) };
}

/**
 * Jestli změna nákladu nechala náklad zrušený (#1549). Nová změna nákladu v kontraktu = nový záznam (typ to vynutí).
 */
const leavesCancelled: { readonly [Change in CostChange]: boolean } = {
  cost_recorded: false,
  cost_receipt_attached: false,
  cost_receipt_detached: false,
  cost_clarified: false,
  cost_corrected: false,
  cost_cancelled: true,
  cost_restored: false,
};

/**
 * Jestli krok nechal u nákladu účtenku (#1549). Server říká `undoable` jen u kroku, jehož účtenka je pořád u nákladu, takže
 * krok doložení bez `undoable` už účtenku u nákladu nemá (odpojená vrácením z deníku, nebo nahrazená).
 */
const leavesReceipt: { readonly [Change in CostChange]: boolean } = {
  cost_recorded: false,
  cost_receipt_attached: true,
  cost_receipt_detached: false,
  cost_clarified: false,
  cost_corrected: false,
  cost_cancelled: false,
  cost_restored: false,
};

/**
 * Náklad kroku je teď jinak, než ho krok nechal (zápis vrácený z deníku, zrušení vrácené obnovením): řádek řekne, jak
 * to s nákladem je teď, místo „udělala sama“. Jinak nic neříká a rozhodne druh kroku.
 */
function fromCost({ change, cost, undoable }: DrawerStep): StepState | null {
  if (cost === undefined || !known(leavesCancelled, change)) return null;
  if (leavesReceipt[change] && !undoable) return { form: 'taken', origin: texts.costNow.receiptDetached };
  if (leavesCancelled[change] === cost.cancelled) return null;

  return { form: 'taken', origin: cost.cancelled ? texts.costNow.cancelled : texts.costNow.valid };
}

/** Jinak řekne druh kroku, jak řemeslník vyřídil návrh, ze kterého krok vznikl. */
function fromKind({ kind, proposal }: DrawerStep, { reader, assistant }: Speakers): StepState {
  const settled = proposal === null ? null : (proposal.outcome ?? 'pending');
  const { form, origin } = stepKindOf(kind);

  return { form, origin: origin(known(texts.proposal, settled) ? inGender(texts.proposal[settled], reader) : null, assistant) };
}

/**
 * Jak krok `step` dopadl: zpráva, kterou nese, pak příkaz, který neprošel, pak náklad, který je teď jinak, pak druh kroku. Co řádek
 * říká o tom, kdo čte, je v jeho rodě („schválila jsi ty“, #992); co říká o parťákovi, je v jeho rodě a s jeho jménem (#457).
 * Krok z myšlení za tím řekne, proč se parťák ozval (#197).
 */
export function stepState(step: DrawerStep, speakers: Speakers): StepState {
  const state = fromMessage(step.message, speakers) ?? fromCommand(step.command_outcome, speakers.assistant) ?? fromCost(step) ?? fromKind(step, speakers);
  const why = stepWhy(step, speakers.assistant);

  return why === null ? state : { ...state, origin: texts.because(state.origin, why) };
}
