import type { paths } from '@remeslobot/contracts';
import { appointmentSpan, calendarDay, clockRange, dateOf, datedSpan, spokenDate, spokenRange } from '@/time/calendar/calendarDates';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { colors, widgetSizes } from '@/ui/theme';
import { calendarDetailTexts as texts } from '../../calendarDetailTexts';
import type { DetailContent, DetailLine } from '../../DetailSheet';

/** Volné okno z API, jak ho čte detail (`GET /companies/{company}/calendar/window`). */
export type WindowData = paths['/companies/{company}/calendar/window']['get']['responses'][200]['content']['application/json'];

const iconLine = (key: string, name: IconName, title: string, subtitle?: string): DetailLine => ({
  key,
  leading: <Icon name={name} size={widgetSizes.headerIconSize} tint={colors.text.ink} />,
  title,
  ...(subtitle === undefined ? {} : { subtitle }),
});

/** Čekající termíny, které do okna zasahují: kdo, kdy a na koho čekají. */
const proposalLines = ({ proposals }: WindowData): DetailLine[] =>
  proposals.map(({ appointment_id, state, job, customer, start, end }) =>
    iconLine(appointment_id, 'clock', texts.window.proposal(customer ?? job, clockRange(start, end), texts.window.proposalState[state] ?? state), customer === null ? undefined : job),
  );

/**
 * Obsah detailu volného okna (návrh 7f): štítek „volno“, kdy to je, jestli ho výloha zákazníkům nabízí a které
 * čekající termíny do něj zasahují. Okno, které už není celé volné, to říká místo „volno“. Tlačítka okno v téhle verzi nemá
 * (TODO(#609) „Nabídni“, TODO(#610) „Nech mi volno“).
 */
export function windowContent(data: WindowData): DetailContent {
  const { starts_at, ends_at, available, offered_to_customers } = data;

  return {
    title: texts.windowTitle,
    badge: { kind: 'waiting', text: available === false ? texts.window.taken : texts.window.free },
    when: [{ text: datedSpan(starts_at, appointmentSpan(starts_at, ends_at)), spoken: `${spokenDate(calendarDay(dateOf(starts_at)))}, ${spokenRange(starts_at, ends_at)}` }],
    lines: [...(offered_to_customers === null ? [] : [iconLine('offered', 'storefront', offered_to_customers ? texts.window.offered : texts.window.notOffered)]), ...proposalLines(data)],
    actions: [],
    say: texts.say.free,
  };
}
