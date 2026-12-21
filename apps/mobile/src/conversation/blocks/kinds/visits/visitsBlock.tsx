import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { Icon } from '@/ui/icon/Icon';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, widgetSizes } from '@/ui/theme';
import type { BlockContext, BlockModule, BlockSlots } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { appointmentPress, customerOf, spokenWorkOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { calendarDay, clockRange, dateOf, monthShortYear, spokenDate, spokenRange } from '@/time/calendar/calendarDates';

/**
 * Starší blok bez `total` nese nejvýš tolik návštěv (`VisitsTool::VISITS`): od tohoto počtu by číslo
 * mohlo lhát, proto „poslední návštěvy“. Nový blok říká skutečný počet (`total`, #602).
 */
const VISITS_LIMIT = 20;

type VisitsSlots = BlockSlots<'visits'>;

/** Kolik návštěv („2 návštěvy“), bez nich věta; u staršího bloku od stropu „poslední návštěvy“. */
function countOf({ total, visits }: VisitsSlots): string {
  const count = total ?? visits.length;

  return count === 0 ? blockTexts.noVisits : total === undefined && count >= VISITS_LIMIT ? blockTexts.latestVisits : blockTexts.visits(count);
}

/** Zákazník: avatar s iniciálou (bez ní ikona), jméno a pod ním počet „ze šuplíku“ (návrh 7f). */
function customerRow(slots: VisitsSlots) {
  const { person_id, initial } = slots;
  const name = customerOf(slots);
  const leading =
    person_id !== undefined && initial !== undefined ? (
      <Avatar kind="person" personId={person_id} initials={initial} name={name} size="medium" />
    ) : (
      <Icon name="users" size={widgetSizes.headerIconSize} tint={colors.text.ink} />
    );

  return <ListRow key="customer" leading={leading} title={name} subtitle={[countOf(slots), blockTexts.fromDrawer].join(' · ')} />;
}

/**
 * Návštěva: den, zakázka s délkou z časů („Oprava prahu · 2,5 h“), druh a čas.
 * TODO(#1526): částka a „zaplaceno“ u návštěvy (návrh 7f), až budou platby.
 */
function visitRow(part: AppointmentPart, openDetail: BlockContext['openDetail']) {
  const day = calendarDay(dateOf(part.start));
  const minutes = (Date.parse(part.end) - Date.parse(part.start)) / 60000;

  return (
    <DateRow
      key={`${part.appointment_id}:${part.start}`}
      when="earlier"
      tile={{ label: monthShortYear(day), number: String(day.day), order: 'numberFirst' }}
      spoken={[spokenDate(day), spokenWorkOf(part), spokenRange(part.start, part.end)].join(', ')}
      title={[part.job, blockTexts.hours(minutes)].join(' · ')}
      detail={[blockTexts.kinds[part.kind], clockRange(part.start, part.end)].filter(Boolean).join(' · ')}
      {...appointmentPress(openDetail, part)}
    />
  );
}

/**
 * Návštěvy u zákazníka (návrh 7f, „Kdy jsem byl u Malého?“): zákazník s avatarem a skutečným
 * počtem návštěv ze šuplíku, pod tím návštěvy od nejnovější s datem, zakázkou, délkou, druhem
 * a časem, pod kartou odkaz na detail zákazníka v šuplíku. Zákazník krátkým jménem, bez něj celým
 * (#484). Starší blok bez ID zákazníka odkaz nemá. Klepnutí na návštěvu otevře detail termínu (#606).
 */
export const visitsBlock: BlockModule<'visits'> = (slots, { openPerson, openDetail }) => {
  const { person_id, visits } = slots;

  return {
    rows: [customerRow(slots), ...visits.map((part) => visitRow(part, openDetail))],
    ...(person_id === undefined ? {} : { link: { label: blockTexts.openInDrawer, onPress: () => openPerson(person_id) } }),
  };
};
