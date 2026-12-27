import type { CommandFace } from '@/conversation/proposals/kinds/approval/commandFace';
import { documentFigures, isAmount, itemsOf, objectOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import { EditableLines } from '@/conversation/proposals/kinds/approval/document/EditableLines';
import type { EditableCardLines } from '@/conversation/proposals/lines/cardLines';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { countForm } from '@/text/countForm';
import { amountOf } from '@/text/figures';

/** Texty karty jednoho příkazu: co čte čtečka, jak se jmenuje součet a (volitelně) proč nejde schválit s odhadem sazby. */
export type DocumentFaceTexts = {
  readonly spoken: (recipient: string, items: string, payable: string) => string;
  readonly payable: string;
  readonly estimatedRate?: string;
};

/**
 * Obsah karty příkazu, který odesílá doklad nebo nabídku (`send_quote`, `resend_document`, #1532): položky se
 * sazbou, rekapitulace DPH a částka z `preview` vstupu karty (`DocumentCardPreview` na serveru), tedy to, co potvrzovací
 * list před podpisem ukáže přesně, a znění zprávy zákazníkovi (`preview.message`), je-li ho co ukázat (#2011). Částky jsou z API, karta nic nepočítá. Náhled, který tahle verze aplikace nepřečte,
 * karta neukáže a schválit nejde: souhlas s něčím, co nejde přečíst, nesmí být na jedno ťuknutí. Položka s odhadnutou
 * sazbou je označená a je-li pro příkaz uvedený důvod (`estimatedRate`), schválení vypne. Karta příkazu, jehož
 * položky jde upravit (`editable`, „Poslat nabídku?“ #1536), je ťuknutím otevře k přepsání jako karta faktury.
 */
export function documentFace(input: ProposalAnswer, texts: DocumentFaceTexts, editable?: EditableCardLines): CommandFace {
  const preview = objectOf(input.preview);
  const payable = preview?.payable;
  const figures = preview && isAmount(payable) ? documentFigures(preview, payable) : undefined;
  if (figures === undefined || !isAmount(payable)) return { unavailable: proposalTexts.document.unreadable, card: { text: { body: proposalTexts.document.unreadable } } };
  const recipient = typeof preview?.recipient === 'string' && preview.recipient !== '' ? preview.recipient : proposalTexts.document.nameless;
  const value = amountOf(payable);
  const message = typeof preview?.message === 'string' && preview.message !== '' ? preview.message : undefined;

  return {
    card: {
      // Znění zprávy je ze serveru, tatáž věta, která odejde (#2011); karta ho jen ukáže, nic neskládá.
      ...(message === undefined ? {} : { text: { title: proposalTexts.document.message, body: message } }),
      spoken: texts.spoken(recipient, countForm(itemsOf(figures.lines).length, proposalTexts.document.items), value),
      rows: [<EditableLines key="lines" figures={figures} sections={[]} editable={editable} />],
      total: { label: texts.payable, value },
    },
    ...(texts.estimatedRate !== undefined && figures.lines.some(({ estimated }) => estimated) ? { unavailable: texts.estimatedRate } : {}),
  };
}
