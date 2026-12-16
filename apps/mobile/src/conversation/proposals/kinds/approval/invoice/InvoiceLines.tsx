import { useContext, useState } from 'react';
import { DocumentLines, type DocumentSection } from '@/conversation/proposals/kinds/approval/document/DocumentLines';
import type { DocumentFigures } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import { LineEditor } from '@/conversation/proposals/lines/LineEditor';
import { CardLinesContext, withLine, type CardLine } from '@/conversation/proposals/lines/cardLines';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

type Props = {
  readonly figures: DocumentFigures;
  readonly sections: readonly DocumentSection[];
  /** Položky ve tvaru pro server a verze konceptu ze vstupu karty (#1490); bez nich se karta neupravuje. */
  readonly editable?: { readonly lines: readonly CardLine[]; readonly expectedVersion: number } | undefined;
};

/**
 * Položky karty „Vystavit a poslat“: ťuknutí na položku ji otevře k přepsání ceny, množství a sazby (#1510).
 * Po uložení server nahradí kartu novou a částky jsou z ní; karta nic nepočítá. Při konfliktu nebo odmítnutí
 * zůstane pole otevřené a důvod řekne karta. Bez úpravy z rozhovoru (příběh, náhled) nebo s položkami, které
 * aplikace nečte stejně jako karta, jsou položky jen k čtení.
 */
export function InvoiceLines({ figures, sections, editable }: Props) {
  const editing = useContext(CardLinesContext);
  const [open, setOpen] = useState<number | null>(null);
  const lines = editable?.lines;
  if (editing === null || editable === undefined || lines === undefined || lines.length !== figures.lines.length) return <DocumentLines figures={figures} sections={sections} />;
  const line = open === null ? undefined : lines[open];
  const save = async (next: CardLine) => {
    if (open !== null && (await editing.revise(editable.expectedVersion, withLine(lines, open, next)))) setOpen(null);
  };

  return (
    <DocumentLines
      figures={figures}
      sections={sections}
      lineEdit={{
        onPress: (index) => setOpen(open === index ? null : index),
        hint: proposalTexts.invoice.edit.hint,
        disabled: editing.busy,
        editing: open,
        editor: line ? <LineEditor key={`editor-${open}`} line={line} busy={editing.busy} onSave={(next) => void save(next)} onCancel={() => setOpen(null)} /> : <></>,
      }}
    />
  );
}
