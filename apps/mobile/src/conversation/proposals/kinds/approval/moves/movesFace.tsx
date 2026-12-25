import { Fragment } from 'react';
import { customerOf } from '@/conversation/blocks/calendar/appointmentParts';
import { timesOf, textIn, type StepTime } from '@/conversation/proposals/kinds/approval/appointment/steps/appointmentStep';
import type { CommandFace } from '@/conversation/proposals/kinds/approval/commandFace';
import { objectOf, objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { countForm } from '@/text/countForm';
import { appointmentSpan, calendarDay, dateOf, datedSpan, spokenAppointmentRange, spokenDate } from '@/time/calendar/calendarDates';
import { dayTileOf } from '@/time/calendar/dayTile';
import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import { CardText } from '@/ui/conversation/widget/kinds/card/CardText';

const texts = proposalTexts.moves;

/** Jeden termín na kartě: kdo, co, kdy ho má teď, jaký čas se navrhne a co se zákazníkovi napíše. */
type Move = { readonly customer: string; readonly job: string; readonly now: StepTime; readonly offered: StepTime; readonly message: string };

/** Celé rozmezí termínu: od začátku první části do konce poslední. */
function spanOf(value: unknown): StepTime | undefined {
  const parts = timesOf(value);

  return parts && { starts_at: parts[0].starts_at, ends_at: parts[parts.length - 1].ends_at };
}

/** Položka vstupu (`MoveAppointmentsCommand::item()` na serveru); položku, ze které něco chybí, karta nepřečte. */
function moveOf(item: ProposalAnswer): Move | undefined {
  const propose = objectOf(item.propose);
  const message = textIn((objectOf(item.message) ?? {}) as ProposalAnswer, 'text');
  const job = textIn(item, 'job');
  const now = spanOf(propose?.previous_parts);
  const offered = spanOf(propose?.parts);
  if (message === undefined || job === undefined || now === undefined || offered === undefined) return undefined;

  return { customer: customerOf({ customer: textIn(item, 'customer') ?? null }), job, now, offered, message };
}

const shownTime = ({ starts_at: start, ends_at: end }: StepTime) => datedSpan(start, appointmentSpan(start, end));

const spokenTime = ({ starts_at: start, ends_at: end }: StepTime) => `${spokenDate(calendarDay(dateOf(start)))} ${spokenAppointmentRange(start, end)}`;

const moveRow = ({ customer, job, now, offered, message }: Move, index: number) => (
  <Fragment key={index}>
    <DateRow
      {...dayTileOf(calendarDay(dateOf(now.starts_at)), null)}
      spoken={[customer, job, texts.now(spokenTime(now)), texts.offered(spokenTime(offered))].join(', ')}
      caption={texts.now(shownTime(now))}
      title={`${customer} · ${job}`}
      detail={texts.offered(shownTime(offered))}
    />
    <CardText body={texts.message(message)} />
  </Fragment>
);

/**
 * Přesun termínů, do kterých padla nepřítomnost nebo obsazený čas (#1611, 26a): seznam „kdo · co · navrhnu kdy“ a pod každým
 * termínem znění zprávy, která zákazníkovi odejde. Kartu, na které aplikace nepřečte jediný termín, neukáže napůl:
 * zůstane věta ze serveru, která vypisuje všechny termíny i zprávy, takže je pořád vidět, co se schvaluje.
 */
export function movesFace(input: ProposalAnswer): CommandFace {
  const moves = objectsOf(input.items)?.map((item) => moveOf(item as ProposalAnswer));
  if (moves === undefined || moves.length === 0 || !moves.every((move) => move !== undefined)) return {};

  return { sentence: texts.sentence(moves.length), card: { spoken: texts.spoken(countForm(moves.length, texts.count)), rows: moves.map(moveRow) } };
}
