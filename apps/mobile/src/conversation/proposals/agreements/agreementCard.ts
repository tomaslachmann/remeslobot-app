import type { components } from '@remeslobot/contracts';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';

/** Karta dohod (#2538), jak ji spočítal server: ve výpisu návrhů a po každém výběru znovu z náhledu. Aplikace o dohodách nic neví. */
export type AgreementCard = components['schemas']['AgreementCardResource'];

export type AgreementCrossing = AgreementCard['crossings'][number];

/** Co řemeslník na kartě vybral (`parts` = pořadí dohod) a jak zatím odpověděl na střety. */
export type AgreementSelection = { readonly parts: readonly number[]; readonly crossings: readonly AgreementCrossing[] };

/**
 * Karta, která se skládá na telefonu: víc dohod, nebo víc střetů. Jedné dohodě s nejvýš jednou otázkou stačí volby
 * z `answer_options`.
 */
export const isComposed = ({ agreements }: OpenProposal): boolean => agreements !== undefined && (agreements.parts.length > 1 || agreements.crossings.length > 1);

const sameCrossing = (one: AgreementCrossing, other: AgreementCrossing) => one.between.join() === other.between.join();

/** Střet s odpovědí na místo dosavadního. */
export const withDecision = (crossings: readonly AgreementCrossing[], crossing: AgreementCrossing, decision: AgreementCrossing['decision']): readonly AgreementCrossing[] =>
  crossings.map((each) => (sameCrossing(each, crossing) ? { ...each, decision } : each));

/** Dotaz na náhled: střety s odpovědí `act` a `ask`, dvojice spojená dvojtečkou. */
export function previewQuery({ parts, crossings }: AgreementSelection) {
  const pairs = (decision: string) =>
    crossings
      .filter((crossing) => crossing.decision === decision)
      .map(({ between }) => between.join(':'))
      .join(',');
  const [act, ask] = [pairs('act'), pairs('ask')];

  return { parts: parts.join(','), ...(act === '' ? {} : { act }), ...(ask === '' ? {} : { ask }) };
}

/** Souhlas s kartou přesně tak, jak ji řemeslník viděl: server ho vezme, jen když by dnes řekla totéž (`basis`). */
export const approvalAnswer = ({ crossings, basis }: AgreementCard, parts: readonly number[]): ProposalAnswer => ({
  decision: 'approve',
  parts: [...parts],
  ...(crossings.length === 0 ? {} : { crossings: crossings.map(({ between, decision }) => ({ between: [...between], decision })) }),
  basis,
});
