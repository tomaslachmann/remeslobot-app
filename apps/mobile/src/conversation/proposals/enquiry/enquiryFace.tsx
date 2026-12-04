import type { ReactElement } from 'react';
import { mapHint, openMap } from '@/places/map/openMap';
import { roomTexts } from '@/room/roomTexts';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { Icon } from '@/ui/icon/Icon';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, widgetSizes } from '@/ui/theme';
import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { appointmentRows } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import type { OpenProposal, ProposalFace } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

type Enquiry = NonNullable<OpenProposal['enquiry']>;

const texts = proposalTexts.enquiry;

/**
 * Kdo a kontakt na jednom řádku. Když kartu už někdo jmenuje (hlavička zprávy zákazníka, řádek termínu),
 * jméno se neopakuje a řádek nese jen kontakt; rozhodují data výpisu, ne druh návrhu. Člověk bez jména
 * se ukazuje kontaktem, ten se pak neopakuje. Návrh bez místnosti řádek nemá.
 */
function customerRow(proposal: OpenProposal): readonly ReactElement[] {
  const person = proposalPerson(proposal);
  if (person === null) return [];
  const contact = proposal.customer?.identifier ?? null;
  // Řádek termínu bere jméno z `customer` termínu (`customerOf`); bez něj nikoho nejmenuje.
  const named = proposal.customer_message !== undefined || proposal.appointments.some((part) => part.customer !== null);
  const lines = [named ? null : person.shown, contact === person.shown && (!named || proposal.customer_message !== undefined) ? null : contact].flatMap((line) => line ?? []);
  const [title, subtitle] = lines;
  if (title === undefined) return [];

  return [
    <ListRow
      key="enquiry-customer"
      leading={<Avatar kind="person" personId={person.personId} initials={person.initial} name={person.shown} size="small" />}
      title={title}
      {...(subtitle === undefined ? {} : { subtitle })}
    />,
  ];
}

/** Adresa ze záznamu, neověřenou řemeslník pozná; `null` je mezera a karta ji řekne. Ťuknutí na adresu otevře mapu (#886). */
const siteRow = ({ site }: Enquiry) => (
  <ListRow
    key="enquiry-site"
    leading={<Icon name="navigate" size={widgetSizes.headerIconSize} tint={colors.text.ink} />}
    title={site === null ? texts.noSite : roomTexts.site(site)}
    {...(site === null ? {} : { onPress: () => void openMap(site.address), trailing: { kind: 'external' } as const, hint: mapHint })}
  />
);

/**
 * Fakta ze záznamů (#1199): kdo a kontakt, adresa a termíny karty. Termín, který karta už ukazuje
 * (`shown`, klíče jejích řádků), se neopakuje; kartě bez termínu řádek nechybí, co je otevřené, říká zápis.
 */
function factRows(proposal: OpenProposal, enquiry: Enquiry, shown: ReadonlySet<string | null>): readonly ReactElement[] {
  const appointments = appointmentRows(
    proposal.appointments,
    proposal.appointments.map(({ appointment_id: id }) => ({ id })),
  );

  return [...customerRow(proposal), siteRow(enquiry), ...appointments.filter(({ key }) => !shown.has(key))];
}

/**
 * Zápis poptávky jako podklad z rozhovoru, ne jako výrok Báry (review #1232 L1): dva odstavce, o co jde
 * a co je otevřené. Prázdný odstavec se vynechá, bez obou podklad není.
 */
function briefSource({ brief }: Enquiry): CardContent['source'] | undefined {
  const paragraphs = brief === null ? [] : [brief.about.trim(), brief.open.trim() === '' ? '' : texts.open(brief.open.trim())].filter((paragraph) => paragraph !== '');

  return paragraphs.length === 0 ? undefined : { header: { icon: 'chatText', title: texts.fromConversation }, text: { body: paragraphs.join('\n\n') } };
}

/**
 * Poptávka, kterou návrh nese (`enquiry`, CONTEXT: Karta poptávky): pod to, co karta druhu ukazuje,
 * přidá fakta ze záznamů a pod ně zápis poptávky. Jedno místo pro všechny druhy, moduly o poptávce
 * nevědí: karta termínu tak nese tytéž řádky jako karta poptávky. Návrh bez karty (oznámení, otázka
 * větou) kartu poptávky dostane a věta tiché varianty se stane větou nad ní; kdyby druh vrátil větu
 * i tichou variantu, její text zůstane jako text karty. Skládá se z výpisu při každém vykreslení, takže
 * se karta doplňuje na místě.
 */
export function withEnquiry(face: ProposalFace, proposal: OpenProposal): ProposalFace {
  const { enquiry } = proposal;
  if (enquiry === undefined) return face;
  const { widget, approval, ...rest } = face;
  const quiet = widget?.kind === 'quiet' ? widget.content.text : undefined;
  const sentence = face.sentence ?? quiet;
  const card: CardContent =
    widget?.kind === 'card' ? widget.content : { header: { icon: 'hammer', title: enquiry.title }, ...(quiet === undefined || quiet === sentence ? {} : { text: { body: quiet } }) };
  const rows = card.rows ?? [];
  const source = briefSource(enquiry);

  return {
    ...rest,
    ...(sentence === undefined ? {} : { sentence }),
    widget: { kind: 'card', content: { ...card, rows: [...rows, ...factRows(proposal, enquiry, new Set(rows.map(({ key }) => key)))], ...(source ? { source } : {}) } },
    ...(approval ? { approval } : {}),
  };
}
