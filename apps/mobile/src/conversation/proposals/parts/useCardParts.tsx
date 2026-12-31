import { useState } from 'react';
import type { ProposalAnswer, ProposalApproval, ProposalFace } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { notesFor, type CardPart } from './cardParts';

const texts = proposalTexts.parts;

/** Karta tak, jak ji teď ukázat, a volba, která výběr otevře (`null`: není z čeho vybírat, nebo už otevřený je). */
type ShownParts = { readonly face: ProposalFace | null; readonly edit: { readonly label: string; readonly onPress: () => void } | null };

/** Souhlas jen s částmi `chosen`: stejná odpověď jako u celé karty, jen s vybranými částmi. */
function approvalOf(approval: ProposalApproval, chosen: readonly number[]): ProposalApproval {
  const answer: ProposalAnswer = { ...approval.answer, parts: [...chosen] };

  return {
    ...approval,
    label: texts.approve,
    answer,
    send: (target, key) => target.answer(answer, key, ...(approval.signed ? [{ signed: true } as const] : [])),
    ...(chosen.length === 0 ? { unavailable: texts.nothingChosen } : {}),
  };
}

/**
 * Výběr z částí karty (#2538): napřed jen řádky a „Upravit“ mezi odpověďmi, po něm zaškrtávátka a „Potvrdit vybrané“.
 * Co bez čeho nic neudělá, říkají věty od serveru nad tlačítky a mění se s výběrem. Karta bez částí projde beze změny.
 * `disabled`: odpovědět teď nejde (běží odeslání, není signál), výběr stojí.
 */
export function useCardParts(face: ProposalFace | null, disabled: boolean): ShownParts {
  const [chosen, setChosen] = useState<readonly number[] | null>(null);
  if (!face?.widget || face.widget.kind !== 'card' || face.parts === undefined) return { face, edit: null };
  const { items, notes, choosable } = face.parts;
  const selected = chosen ?? choosable;
  const toggle = (index: number) => setChosen(selected.includes(index) ? selected.filter((each) => each !== index) : choosable.filter((each) => each === index || selected.includes(each)));
  const row = ({ index, title, detail, mark }: CardPart) => (
    <ListRow
      key={index}
      title={title}
      subtitle={detail}
      {...(mark === undefined ? {} : { trailing: { kind: 'value', text: mark } })}
      {...(chosen !== null && choosable.includes(index) ? { checked: selected.includes(index), onPress: () => toggle(index), disabled } : {})}
    />
  );
  const beforeChoices = [face.beforeChoices, ...notesFor(notes, selected)].filter(Boolean).join('\n');

  return {
    face: {
      ...face,
      widget: { kind: 'card', content: { ...face.widget.content, rows: items.map(row) } },
      ...(beforeChoices === '' ? {} : { beforeChoices }),
      ...(face.approval && chosen !== null ? { approval: approvalOf(face.approval, selected) } : {}),
    },
    edit: chosen === null && choosable.length > 1 ? { label: texts.edit, onPress: () => setChosen(choosable) } : null,
  };
}
