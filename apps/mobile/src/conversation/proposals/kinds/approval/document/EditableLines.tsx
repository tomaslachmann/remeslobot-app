import { useContext, useState } from 'react';
import { DocumentLines, type DocumentSection } from '@/conversation/proposals/kinds/approval/document/DocumentLines';
import { itemsOf, type DocumentFigures } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import { LineEditor } from '@/conversation/proposals/lines/LineEditor';
import { CardLinesContext, withLine, type CardLine, type EditableCardLines } from '@/conversation/proposals/lines/cardLines';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

type Props = {
  readonly figures: DocumentFigures;
  readonly sections: readonly DocumentSection[];
  /** Položky ve tvaru pro server a verze ze vstupu karty (`editableOf`); bez nich se karta neupravuje. */
  readonly editable?: EditableCardLines | undefined;
};

/**
 * Položky karty, které jdou upravit („Vystavit a poslat“ #1510, „Poslat nabídku?“ #1536): ťuknutí na položku ji
 * otevře k přepsání ceny, množství a sazby.
 * Po uložení server nahradí kartu novou a částky jsou z ní; karta nic nepočítá. Při konfliktu nebo odmítnutí
 * zůstane pole otevřené a důvod řekne karta. Bez úpravy z rozhovoru (příběh, náhled) nebo s položkami, které
 * aplikace nečte stejně jako karta, jsou položky jen k čtení. Řádky slev (#2444) mezi položky k úpravě nepatří:
 * karta je ukáže, server je po úpravě položek dopočítá znovu.
 */
export function EditableLines({ figures, sections, editable }: Props) {
  const editing = useContext(CardLinesContext);
  const [open, setOpen] = useState<number | null>(null);
  const lines = editable?.lines;
  if (editing === null || editable === undefined || lines === undefined || lines.length !== itemsOf(figures.lines).length) return <DocumentLines figures={figures} sections={sections} />;
  // Otevřený je řádek karty; mezi položkami pro server má pořadí bez řádků slev před ním.
  const item = open === null ? null : itemsOf(figures.lines.slice(0, open)).length;
  const line = item === null ? undefined : lines[item];
  const save = async (next: CardLine) => {
    if (item !== null && (await editing.revise(editable.expectedVersion, withLine(lines, item, next)))) setOpen(null);
  };

  return (
    <DocumentLines
      figures={figures}
      sections={sections}
      lineEdit={{
        onPress: (index) => setOpen(open === index ? null : index),
        hint: proposalTexts.lines.edit.hint,
        disabled: editing.busy,
        editing: open,
        editor: line ? <LineEditor key={`editor-${open}`} line={line} busy={editing.busy} onSave={(next) => void save(next)} onCancel={() => setOpen(null)} /> : <></>,
      }}
    />
  );
}
