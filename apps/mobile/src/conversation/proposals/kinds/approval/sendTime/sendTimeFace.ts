import type { ProposalAnswer, ProposalFace, ProposalOf } from '@/conversation/proposals/proposalModule';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { sendTimeTexts as texts, type SendLabels } from './sendTimeTexts';

/** Co čas odeslání přidá kartě: popisek souhlasu, věta po odkladu a věty kolem tlačítek. */
type SendTimeFace = {
  /** Popisek souhlasu s časem; `undefined`: čas, který aplikace neumí říct, se neukáže. */
  readonly labelOf: (answer: ProposalAnswer) => string | undefined;
  /** Věta, která zůstane po odkladu; ostatní volby nechají výchozí. */
  readonly outcomeOf: (answer: ProposalAnswer) => string | undefined;
} & Pick<ProposalFace, 'beforeChoices' | 'afterChoices'>;

/**
 * Čas odeslání zprávy na kartě (#2550): kdy zpráva odejde, počítá server (`send_time` a `send_at` v odpovědích), aplikace to
 * jen řekne. `channel`: kudy zpráva odejde, pokud to karta ví; v noci upozorní, že SMS zákazníkovi pípne.
 */
export function sendTimeFace({ send_time: time }: ProposalOf<'approval'>, labels: SendLabels, channel: unknown, assistant: Assistant): SendTimeFace {
  const later = time?.later ?? null;
  const spokenOf = ({ send_at: at }: ProposalAnswer) => (later !== null && at === later.at ? later.spoken : undefined);
  const before = time?.too_late ? texts.tooLate(time.too_late) : time?.night && later !== null ? texts.night(assistant) : undefined;

  return {
    labelOf: (answer) => {
      if (answer.send_at === 'now') return later === null ? (labels.only ?? labels.now) : labels.now;
      const spoken = spokenOf(answer);

      return spoken === undefined ? undefined : labels.later(spoken);
    },
    outcomeOf: (answer) => {
      const spoken = spokenOf(answer);

      return spoken === undefined ? undefined : texts.waits(spoken);
    },
    ...(before === undefined ? {} : { beforeChoices: before }),
    ...(time?.night && channel === 'sms' ? { afterChoices: texts.rings } : {}),
  };
}
