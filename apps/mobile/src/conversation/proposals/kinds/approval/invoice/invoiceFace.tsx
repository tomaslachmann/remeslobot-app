import { issuedDocument, type CommandFace } from '@/conversation/proposals/kinds/approval/commandFace';
import { documentFigures, isAmount, objectOf, objectsOf, type DocumentFigure } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import { figureList, type DocumentSection } from '@/conversation/proposals/kinds/approval/document/DocumentLines';
import { cardLinesOf } from '@/conversation/proposals/lines/cardLines';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { countForm } from '@/text/countForm';
import { amountOf, ibanOf } from '@/text/figures';
import { channelKinds, channelNamed } from '@/ui/conversation/channel/channelKinds';
import { InvoiceLines } from './InvoiceLines';

const texts = proposalTexts.invoice;

type Json = Readonly<Record<string, unknown>>;

const textOf = (value: unknown): string | undefined => (typeof value === 'string' && value !== '' ? value : undefined);

/** Popisek s hodnotou, jen když hodnota je. */
const figure = (label: string, value: string | undefined): DocumentFigure[] => (value === undefined ? [] : [{ label, value }]);

/** Věty z `preview.blockers` a `preview.warnings` (`{code, reason}`); chybějící pole je bez vět, nečitelné `undefined`. */
function reasonsOf(value: unknown): readonly string[] | undefined {
  if (value === undefined) return [];
  const reasons = objectsOf(value)?.map(({ reason }) => textOf(reason));

  return reasons?.every((each) => each !== undefined) ? (reasons as string[]) : undefined;
}

/** Proč faktura neodejde: server posílá v `preview.unsent` kód řetězcem (`customer_refused`, `no_contact`); čte se i objekt s `code`. */
function unsentText(unsent: unknown): string {
  const code = typeof unsent === 'string' ? unsent : textOf(objectOf(unsent)?.code);

  return code !== undefined && Object.hasOwn(texts.unsentReasons, code) ? texts.unsentReasons[code]! : texts.unsent;
}

/** Kanál, kterým faktura po schválení odejde; bez kanálu se jen vystaví. Kanál, který aplikace nezná, řádek nemá. */
function channelOf(channel: unknown, unsent: unknown): DocumentFigure[] {
  if (channel === null) return [{ label: texts.channel, value: unsentText(unsent) }];
  const name = typeof channel === 'string' ? channelNamed(channel) : undefined;

  return figure(texts.channel, name && channelKinds[name].label);
}

function paymentOf({ payment_method: method, due_days: days }: ProposalAnswer): DocumentFigure[] {
  const due = isAmount(days) && days >= 0 ? (days === 0 ? texts.dueNow : texts.dueIn(countForm(days, texts.days))) : undefined;

  return [...figure(texts.payment, typeof method === 'string' && Object.hasOwn(texts.methods, method) ? texts.methods[method] : undefined), ...figure(texts.due, due)];
}

/** Adresa odběratele jedním řádkem („Dlouhá 12, 110 00 Praha“); prázdné části vynechá. */
function addressOf(address: Json | undefined): string | undefined {
  if (address === undefined) return undefined;
  const street = [textOf(address.street), textOf(address.building_number)].filter(Boolean).join(' ');
  const city = [textOf(address.postal_code), textOf(address.city)].filter(Boolean).join(' ');

  return textOf([street, city, textOf(address.country)].filter(Boolean).join(', '));
}

/** Položky a verze konceptu, které karta při úpravě pošle serveru (#1490); bez verze nebo čitelných položek se karta neupravuje. */
function editableOf({ expected_version: version }: ProposalAnswer, preview: Json) {
  const lines = cardLinesOf(preview);

  return lines !== undefined && typeof version === 'number' && Number.isInteger(version) ? { lines, expectedVersion: version } : undefined;
}

/**
 * Karta „Vystavit a poslat“ (`issue_invoice`, #1507) ze vstupu karty (`InvoiceCardInput` na serveru): komu, kudy
 * odejde, platba a splatnost, položky se sazbami a rekapitulací DPH a k úhradě. Částky jsou z API, karta nic
 * nepočítá. Co vystavení brání (`preview.blockers`), řekne karta nad položkami a schválení vypne s tímhle důvodem;
 * stejně tak položka s odhadnutou sazbou, kdyby ji server mezi důvody neposlal. Upozornění, která vystavení nebrání,
 * karta ukáže pod důvody (jednou, nahoře). Náhled, který tahle verze aplikace nepřečte, karta neukáže a schválit nejde:
 * souhlas s něčím, co nejde přečíst, nesmí být na jedno ťuknutí. Celý náhled (údaje odběratele nad jméno, účet, součty) je po podržení a ukáže jen to, co karta nahoře neříká.
 */
export function invoiceFace(input: ProposalAnswer): CommandFace {
  const preview = objectOf(input.preview);
  const { payable } = input;
  const figures = preview && isAmount(payable) ? documentFigures(preview, payable) : undefined;
  const blockers = reasonsOf(preview?.blockers);
  const warnings = reasonsOf(preview?.warnings);
  if (preview === undefined || figures === undefined || blockers === undefined || warnings === undefined || !isAmount(payable)) return { unavailable: texts.unreadable, card: { text: { body: texts.unreadable } } };
  const buyer = objectOf(preview.buyer);
  const name = textOf(buyer?.name) ?? texts.nameless;
  const account = objectOf(preview.bank_account);
  const payment = paymentOf(input);
  const stops = blockers.length > 0 ? blockers : figures.lines.some(({ estimated }) => estimated) ? [texts.estimatedRate] : [];
  const notes = { title: stops.length > 0 ? texts.blocked : texts.warnings, reasons: [...stops, ...warnings] };
  const iban = textOf(account?.iban);
  // Celý náhled je jen to, co karta nahoře neříká: odběratel nad rámec jména a bankovní účet; důvody jsou na kartě.
  const sections: DocumentSection[] = [
    { title: texts.buyerDetails, figures: [...figure(texts.ico, textOf(buyer?.ico)), ...figure(texts.dic, textOf(buyer?.dic)), ...figure(texts.address, addressOf(objectOf(buyer?.address)))] },
    { title: texts.bankAccount, figures: [...figure(texts.account, textOf(account?.number)), ...figure(texts.iban, iban && ibanOf(iban))] },
  ];
  const value = amountOf(payable);

  return {
    card: {
      spoken: texts.spoken(name, countForm(figures.lines.length, proposalTexts.document.items), value),
      lead: figureList([{ label: texts.buyer, value: name }, ...channelOf(input.channel, preview.unsent), ...payment]),
      ...(notes.reasons.length > 0 ? { text: { title: notes.title, body: notes.reasons.join('\n') } } : {}),
      rows: [<InvoiceLines key="lines" figures={figures} sections={sections} editable={editableOf(input, preview)} />],
      total: { label: texts.payable, value },
    },
    ...(stops.length > 0 ? { unavailable: stops.join(' ') } : {}),
    ...issuedDocument(input),
  };
}
