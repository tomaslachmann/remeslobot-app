import { useEffect, useState } from 'react';
import { rejectionOf } from '@/api/rejection';
import type { OpenProposal, ProposalApproval, ProposalFace } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { approvalAnswer, isComposed, withDecision, type AgreementCard, type AgreementSelection } from './agreementCard';
import { CrossingQuestion } from './CrossingQuestion';

const texts = proposalTexts.agreements;

/** Jak dlouho náhled smí trvat, než karta řekne, že na něj čeká; rychlejší odezva nic neukáže, ať karta neproblikává. */
export const SLOW_PREVIEW_MS = 800;

/** Náhled karty po výběru `selection`; nic neukládá, neúspěch vyhodí `Rejection`. */
export type PreviewAgreements = (proposal: OpenProposal, selection: AgreementSelection) => Promise<AgreementCard>;

/** Odpověď serveru na výběr `selection` nad kartou s otiskem `basis`; na jiný už neplatí. */
type Answered = { readonly selection: AgreementSelection; readonly basis: string } & ({ readonly card: AgreementCard } | { readonly failure: string });

/** Karta tak, jak ji teď ukázat; `edit` otevře výběr (`null`: není z čeho vybírat, nebo je otevřený), `failure` proč se nepřepočítala. */
type Shown = { readonly face: ProposalFace | null; readonly edit: { readonly label: string; readonly onPress: () => void } | null; readonly failure: string | null };

/**
 * Karta dohod, která se skládá na telefonu (#2538): dohody po řádcích, „Upravit“ je dá vybrat a každý střet má svou otázku.
 * Po každém ťuknutí ji server spočítá znovu nad dnešními dohodami: odpověď může jiný střet zrušit i přivést a odškrtnutá dohoda
 * s sebou vezme své otázky i to, co na ně řemeslník řekl. Potvrdit jde, až je náhled na světě a má odpověď každá otázka; „Ne“ jde vždy.
 * Po výpadku se náhled vyžádá dalším ťuknutím. Ostatní karty projdou beze změny. `disabled`: odpovědět teď nejde (běží odeslání, není signál).
 */
export function useAgreementCard(proposal: OpenProposal, face: ProposalFace | null, disabled: boolean, preview: PreviewAgreements | undefined): Shown {
  const given = proposal.agreements;
  const [selection, setSelection] = useState<AgreementSelection | null>(null);
  const [answered, setAnswered] = useState<Answered | null>(null);
  const [editing, setEditing] = useState(false);
  const [slow, setSlow] = useState<AgreementSelection | null>(null);
  const basis = given?.basis;

  // Čeká se jen na poslední výběr: odpověď na dřívější se zahodí. Změní-li dohody někdo jiný, přijde ve výpisu nový otisk a náhled se vyžádá znovu.
  useEffect(() => {
    if (selection === null || basis === undefined || preview === undefined) return;
    let current = true;
    const patience = setTimeout(() => setSlow(selection), SLOW_PREVIEW_MS);
    const settle = (result: { readonly card: AgreementCard } | { readonly failure: string }) => {
      clearTimeout(patience);
      if (current) setAnswered({ selection, basis, ...result });
    };
    preview(proposal, selection).then(
      (card) => settle({ card }),
      (error: unknown) => settle({ failure: rejectionOf(error).message }),
    );

    return () => {
      current = false;
      clearTimeout(patience);
    };
    // `proposal` je po každé obnově výpisu nový objekt, rozhoduje jeho otisk.
  }, [basis, preview, selection]);

  if (given === undefined || !isComposed(proposal) || face?.widget?.kind !== 'card') return { face, edit: null, failure: null };

  const result = selection !== null && answered?.selection === selection && answered.basis === basis ? answered : null;
  const failure = result !== null && 'failure' in result ? result.failure : null;
  const current = selection === null ? given : result !== null && 'card' in result ? result.card : null;
  const last = current ?? (answered !== null && 'card' in answered ? answered.card : given);
  const parts = selection?.parts ?? given.parts.map((_, index) => index);
  const crossings = current?.crossings ?? selection?.crossings ?? given.crossings;
  const locked = disabled || preview === undefined;
  const toggle = (index: number) => setSelection({ parts: parts.includes(index) ? parts.filter((each) => each !== index) : [...parts, index].sort((a, b) => a - b), crossings });

  const rows = given.parts.length === 1 ? [] : last.parts.map(({ says, details, holds }, index) => (
    <ListRow
      key={`part-${index}`}
      title={says}
      subtitle={details.join(' ')}
      {...(holds ? { trailing: { kind: 'value', text: texts.holds } } : {})}
      {...(editing && !holds ? { checked: parts.includes(index), onPress: () => toggle(index), disabled: locked } : {})}
    />
  ));
  const questions = crossings.map((crossing) => (
    <CrossingQuestion key={crossing.between.join()} crossing={crossing} disabled={locked} onDecide={(decision) => setSelection({ parts, crossings: withDecision(crossings, crossing, decision) })} />
  ));
  const unavailable = failure
    ?? (editing && parts.every((index) => last.parts[index]?.holds === true) ? texts.nothingChosen
      : current === null ? texts.recounting
        : crossings.some(({ decision }) => decision === null) ? texts.unanswered : undefined);
  const answer = approvalAnswer(last, parts);
  const signed = proposal.requires_signature;
  const approval: ProposalApproval = {
    label: editing ? texts.approveChosen : texts.approve,
    answer,
    ...(signed ? { signed } : {}),
    ...(unavailable === undefined ? {} : { unavailable }),
    send: (target, key) => target.answer(answer, key, ...(signed ? [{ signed } as const] : [])),
  };
  const beforeChoices = [face.beforeChoices, ...last.notes, result === null && selection !== null && slow === selection ? texts.recounting : undefined].filter(Boolean).join('\n');

  return {
    face: {
      ...face,
      sentence: given.parts.length === 1 ? last.text : texts.sentence,
      widget: { kind: 'card', content: { ...face.widget.content, rows: [...rows, ...questions] } },
      ...(beforeChoices === '' ? {} : { beforeChoices }),
      approval,
      replies: face.replies.filter(({ answer: said }) => said?.decision === 'decline'),
    },
    edit: !editing && given.parts.filter(({ holds }) => !holds).length > 1 && !locked ? { label: texts.edit, onPress: () => setEditing(true) } : null,
    failure,
  };
}
