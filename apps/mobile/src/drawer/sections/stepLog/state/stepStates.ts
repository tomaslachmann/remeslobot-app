import type { components } from '@remeslobot/contracts';
import { stepKindOf, type StepForm } from '../kinds/stepKinds';
import { stepLogTexts as texts } from '../stepLogTexts';
import type { DrawerStep } from '../useSteps';

type OutboundStatus = components['schemas']['OutboundStatus'];
type StepMessage = NonNullable<DrawerStep['message']>;

/** Jak krok dopadl: podoba řádku a druhý řádek („schválil jsi ty“, „nakonec neposlala, protože…“). */
export type StepState = { readonly form: StepForm; readonly origin: string };

const said = (text: string) => () => text;

/**
 * Stav zprávy, kterou krok nese (stav z kontraktu); staženou zprávu (`withdrawn`) dispečer před
 * odesláním zastavil a důvod je v `status_reason`. Nový stav v kontraktu = nový záznam (typ to vynutí).
 */
const messageStates: { readonly [Status in OutboundStatus]: (message: StepMessage) => string } = {
  queued: said(texts.message.queued),
  dispatching: said(texts.message.dispatching),
  sent: said(texts.message.sent),
  delivered: said(texts.message.delivered),
  read: said(texts.message.read),
  failed: said(texts.message.failed),
  unknown: said(texts.message.unknown),
  undone: said(texts.message.undone),
  withdrawn: ({ status_reason }) => texts.withdrawn(status_reason === null ? null : (texts.withdrawnBecause[status_reason] ?? null)),
};

const known = <T extends object>(registry: T, key: string | null | undefined): key is Extract<keyof T, string> => typeof key === 'string' && Object.hasOwn(registry, key);

/**
 * Krok se zprávou mluví o zprávě, i stažený: je to jeden krok se stavem, ne „zahodila“
 * (rozhodnutí manažera k #291). Stav, který aplikace nezná, nic neřekne a rozhodne druh kroku.
 */
const fromMessage = (message: DrawerStep['message']): StepState | null =>
  message !== null && known(messageStates, message.status) ? { form: 'taken', origin: messageStates[message.status](message) } : null;

/** Příkaz, který neprošel (`command_outcome`): krok je zahozený a řádek řekne proč. */
function fromCommand(outcome: DrawerStep['command_outcome']): StepState | null {
  const reason = known(texts.outcome, outcome) ? texts.outcome[outcome] : null;

  return reason === null ? null : { form: 'discarded', origin: reason };
}

/** Jinak řekne druh kroku, jak řemeslník vyřídil návrh, ze kterého krok vznikl. */
function fromKind({ kind, proposal }: DrawerStep): StepState {
  const settled = proposal === null ? null : (proposal.outcome ?? 'pending');
  const { form, origin } = stepKindOf(kind);

  return { form, origin: origin(known(texts.proposal, settled) ? texts.proposal[settled] : null) };
}

/** Jak krok `step` dopadl: zpráva, kterou nese, pak příkaz, který neprošel, pak druh kroku. */
export const stepState = (step: DrawerStep): StepState => fromMessage(step.message) ?? fromCommand(step.command_outcome) ?? fromKind(step);
