import type { components } from '@remeslobot/contracts';
import type { ReaderGender } from '@/session/useReaderGender';
import { inGender, type ByGender } from '@/text/byGender';
import { stepKindOf, type StepForm } from '../kinds/stepKinds';
import { stepLogTexts as texts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';

type OutboundStatus = components['schemas']['OutboundStatus'];
type CostChange = Extract<components['schemas']['StepChange'], `cost_${string}`>;
type StepMessage = NonNullable<DrawerStep['message']>;

/** Jak krok dopadl: podoba řádku a druhý řádek („schválil jsi ty“, „nakonec neposlala, protože…“). */
export type StepState = { readonly form: StepForm; readonly origin: string };

const said = (words: ByGender<string>) => (gender: ReaderGender) => inGender(words, gender);

/** Proč dispečer zprávu stáhl, v rodě toho, kdo čte; důvod, který aplikace nezná, se neříká. */
function withdrawnBecause(reason: string | null, gender: ReaderGender): string | null {
  const words = reason === null ? undefined : texts.withdrawnBecause[reason];

  return words === undefined ? null : inGender(words, gender);
}

/**
 * Stav zprávy, kterou krok nese (stav z kontraktu); staženou zprávu (`withdrawn`) dispečer před
 * odesláním zastavil a důvod je v `status_reason`. Nový stav v kontraktu = nový záznam (typ to vynutí).
 */
const messageStates: { readonly [Status in OutboundStatus]: (gender: ReaderGender, message: StepMessage) => string } = {
  queued: said(texts.message.queued),
  dispatching: said(texts.message.dispatching),
  sent: said(texts.message.sent),
  delivered: said(texts.message.delivered),
  read: said(texts.message.read),
  failed: said(texts.message.failed),
  unknown: said(texts.message.unknown),
  undone: said(texts.message.undone),
  withdrawn: (gender, { status_reason }) => texts.withdrawn(withdrawnBecause(status_reason, gender)),
};

const known = <T extends object>(registry: T, key: string | null | undefined): key is Extract<keyof T, string> => typeof key === 'string' && Object.hasOwn(registry, key);

/**
 * Krok se zprávou mluví o zprávě, i stažený: je to jeden krok se stavem, ne „zahodila“
 * (rozhodnutí manažera k #291). Stav, který aplikace nezná, nic neřekne a rozhodne druh kroku.
 */
const fromMessage = (message: DrawerStep['message'], gender: ReaderGender): StepState | null =>
  message !== null && known(messageStates, message.status) ? { form: 'taken', origin: messageStates[message.status](gender, message) } : null;

/** Příkaz, který neprošel (`command_outcome`): krok je zahozený a řádek řekne proč. */
function fromCommand(outcome: DrawerStep['command_outcome']): StepState | null {
  const reason = known(texts.outcome, outcome) ? texts.outcome[outcome] : null;

  return reason === null ? null : { form: 'discarded', origin: reason };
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
function fromKind({ kind, proposal }: DrawerStep, gender: ReaderGender): StepState {
  const settled = proposal === null ? null : (proposal.outcome ?? 'pending');
  const { form, origin } = stepKindOf(kind);

  return { form, origin: origin(known(texts.proposal, settled) ? inGender(texts.proposal[settled], gender) : null) };
}

/**
 * Jak krok `step` dopadl: zpráva, kterou nese, pak příkaz, který neprošel, pak náklad, který je teď jinak, pak druh kroku. Co řádek
 * říká o tom, kdo čte, je v jeho rodě `gender` („schválila jsi ty“, #992).
 */
export const stepState = (step: DrawerStep, gender: ReaderGender): StepState =>
  fromMessage(step.message, gender) ?? fromCommand(step.command_outcome) ?? fromCost(step) ?? fromKind(step, gender);
