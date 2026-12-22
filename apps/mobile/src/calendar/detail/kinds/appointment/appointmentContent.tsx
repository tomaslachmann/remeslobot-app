import type { components, paths } from '@remeslobot/contracts';
import { recordId } from '@/drawer/records/recordSource';
import { openExternal } from '@/links/external/openExternal';
import { appointmentSpan, calendarDay, clockOf, datedSpan, dateOf, shortDate, spokenAppointmentRange, spokenDate } from '@/time/calendar/calendarDates';
import type { DetailAction } from '@/ui/headers/detail/DetailHeader';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { colors, widgetSizes } from '@/ui/theme';
import { calendarDetailTexts as texts } from '../../calendarDetailTexts';
import type { DetailContent, DetailDecision, DetailLine, DetailNotice, DetailWhen } from '../../DetailSheet';
import { callHref, navigationHref } from './appointmentLinks';

/** Termín z API, jak ho čte detail (`GET /companies/{company}/calendar/appointments/{appointment}`). */
export type AppointmentData = paths['/companies/{company}/calendar/appointments/{appointment}']['get']['responses'][200]['content']['application/json'];

type State = components['schemas']['AppointmentState'];

/**
 * Co o termínu říká jeho stav: štítek, jestli se na něj dá navigovat (zrušený a uvolněný termín nikam nevede)
 * a věta dole. Stav, který aplikace nezná (novější server), je bez štítku a bez věty: nic o něm netvrdí.
 */
type StateLook = { readonly badge: { readonly kind: BadgeKindName; readonly text: string } | null; readonly navigable: boolean; readonly say: DetailContent['say'] };

const stateLooks: Readonly<Record<State, StateLook>> = {
  agreed: { badge: { kind: 'quoteAccepted', text: texts.states.agreed }, navigable: true, say: texts.say.agreed },
  awaiting_tradesman: { badge: { kind: 'waitingForYou', text: texts.states.awaitingTradesman }, navigable: true, say: texts.say.awaitingTradesman },
  awaiting_customer: { badge: { kind: 'waiting', text: texts.states.awaitingCustomer }, navigable: true, say: texts.say.awaitingCustomer },
  cancelled: { badge: { kind: 'quoteWithdrawn', text: texts.states.cancelled }, navigable: false, say: null },
  released: { badge: { kind: 'quoteWithdrawn', text: texts.states.released }, navigable: false, say: null },
};

const unknownState: StateLook = { badge: null, navigable: false, say: null };

const lookOf = (state: string): StateLook => (Object.hasOwn(stateLooks, state) ? stateLooks[state as State] : unknownState);

const icon = (name: IconName) => <Icon name={name} size={widgetSizes.headerIconSize} tint={colors.text.ink} />;

/** Řádek s ikonou. */
const iconLine = (key: string, name: IconName, title: DetailLine['title'], subtitle?: string): DetailLine => ({ key, leading: icon(name), title, ...(subtitle === undefined ? {} : { subtitle }) });

/** Kdy termín je: jedna řádka za každou část („út 3. 11. · 9:00–10:00“), čtečce slovy. */
const whenOf = ({ parts }: AppointmentData): readonly DetailWhen[] =>
  parts.map(({ starts_at, ends_at }) => ({
    text: datedSpan(starts_at, appointmentSpan(starts_at, ends_at)),
    spoken: `${spokenDate(calendarDay(dateOf(starts_at)))}, ${spokenAppointmentRange(starts_at, ends_at)}`,
  }));

/** Telefon zákazníka: první kontakt druhu telefon (stejně jako Šuplík ukazuje kontakty od prvního). */
const phoneOf = ({ customer }: AppointmentData): string | null => customer?.identifiers.find(({ type }) => type === 'phone')?.value ?? null;

/** Zákazník: avatar s iniciálou, jméno a telefon; bez jména se ukáže telefon, bez obojího nic. */
function customerLine({ customer }: AppointmentData, phone: string | null): DetailLine[] {
  if (customer === null) return [];
  const name = customer.name ?? phone ?? texts.noCustomer;
  const leading = <Avatar kind="person" personId={recordId(customer.address)} initials={customer.initial ?? ''} name={name} size="medium" />;

  return [{ key: 'customer', leading, title: name, ...(phone === null || customer.name === null ? {} : { subtitle: phone }) }];
}

/** Čas a odkud je návrh: kdo ho navrhl a do kdy podržení platí. */
function proposalLines({ state, proposed_by, hold_expires_at, replaces_appointment_id }: AppointmentData): DetailLine[] {
  const waiting = state === 'awaiting_tradesman' || state === 'awaiting_customer';
  const hold = hold_expires_at === null ? undefined : texts.holdUntil(`${shortDate(calendarDay(dateOf(hold_expires_at)))} ${clockOf(hold_expires_at)}`);

  return [
    // Navrhovatel, kterého aplikace nezná (novější server), řádek nemá.
    ...(waiting && Object.hasOwn(texts.proposedBy, proposed_by) ? [iconLine('proposal', 'clock', texts.proposedBy[proposed_by], hold)] : []),
    ...(replaces_appointment_id === null ? [] : [iconLine('replaces', 'calendar', texts.replaces)]),
  ];
}

/** Zápis poptávky, poznámka firmy a materiál. */
function noteLines({ enquiry_note, company_note, materials }: AppointmentData): DetailLine[] {
  return [
    ...(enquiry_note === null ? [] : [iconLine('enquiry', 'chatText', enquiry_note, texts.enquiryNote)]),
    ...(company_note === null ? [] : [iconLine('company-note', 'chatText', company_note, texts.companyNote)]),
    ...materials.map(({ list, text, amount }, index) => iconLine(`material-${index}`, 'hammer', amount === null ? text : `${text} · ${amount}`, `${texts.material} · ${list}`)),
  ];
}

/** Proběhlá návštěva: fotky zakázky a vystavené faktury (bez odkazů, ty jsou #611). */
function visitLines({ visit }: AppointmentData): DetailLine[] {
  if (visit === null) return [];

  return [
    ...(visit.photo_count === 0 ? [] : [iconLine('photos', 'eye', texts.photos(visit.photo_count))]),
    ...visit.invoices.map(({ address, number, payable, paid, paid_on }) =>
      iconLine(address, 'receipt', paid && paid_on !== null ? texts.invoice.paid(number, payable, shortDate(calendarDay(dateOf(paid_on)))) : texts.invoice.open(number, payable)),
    ),
  ];
}

/**
 * „Navigovat“ a „Zavolat“; bez adresy nebo čísla (a u zrušeného termínu bez navigace) tlačítko chybí.
 * Rozhodnutí o termínu („Potvrdit termín“, „Jiný čas“) jsou v `appointmentDecisions`. TODO(#611): „Ukázat nabídku“, „Otevřít fakturu“ a „Fotky“.
 */
function actionsOf(data: AppointmentData, phone: string | null): DetailAction[] {
  const address = data.job.job_site_address;
  const navigable = lookOf(data.state).navigable && address !== null && address.trim() !== '';

  return [
    ...(navigable ? [{ label: texts.navigate.label, icon: 'navigate' as const, hint: texts.navigate.hint, onPress: () => void openExternal(navigationHref(address)) }] : []),
    ...(phone === null ? [] : [{ label: texts.call.label, icon: 'phone' as const, hint: texts.call.hint, onPress: () => void openExternal(callHref(phone)) }]),
  ];
}

/**
 * Obsah detailu termínu: nadpis (zákazník, bez něj zakázka), štítek stavu, kdy, řádky a tlačítka. `decisions` jsou
 * rozhodnutí, která o termínu jdou udělat, a `notice` jak poslední dopadlo.
 */
export function appointmentContent(data: AppointmentData, decisions: readonly DetailDecision[] = [], notice: DetailNotice | null = null): DetailContent {
  const phone = phoneOf(data);
  const { job, customer, kind, state } = data;
  const look = lookOf(state);
  const address = job.job_site_address;

  return {
    title: customer?.name ?? job.title,
    badge: look.badge,
    when: whenOf(data),
    lines: [
      iconLine('job', 'hammer', job.title, texts.kinds[kind]),
      ...(address === null || address.trim() === '' ? [] : [iconLine('address', 'navigate', address)]),
      ...customerLine(data, phone),
      ...proposalLines(data),
      ...noteLines(data),
      ...visitLines(data),
    ],
    decisions,
    notices: notice === null ? [] : [notice],
    actions: actionsOf(data, phone),
    say: decisions.length > 0 ? texts.say.awaitingTradesmanDecision : look.say,
  };
}
