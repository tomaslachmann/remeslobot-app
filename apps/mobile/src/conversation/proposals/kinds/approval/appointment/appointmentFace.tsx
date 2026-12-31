import { Fragment } from 'react';
import type { CommandFace } from '@/conversation/proposals/kinds/approval/commandFace';
import { objectOf, objectsOf } from '@/conversation/proposals/kinds/approval/document/documentFigures';
import { alternativeRows } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { recipientRow } from '@/conversation/proposals/customer/recipientRow';
import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { appointmentSteps } from './steps/appointmentSteps';
import type { AppointmentPieces } from './steps/appointmentStep';

const { forCustomer } = proposalTexts.approval;

/** Co z kroků řetězu přečte aplikace: kroky mimo registr nebo s nečitelným vstupem nic nepřidají. */
function piecesOf(input: ProposalAnswer): AppointmentPieces {
  const steps = objectsOf(input.steps) ?? [];

  return steps.reduce<AppointmentPieces>((all, { type, input: stepInput }) => {
    const read = typeof type === 'string' ? appointmentSteps.get(type) : undefined;
    const fields = objectOf(stepInput) as ProposalAnswer | undefined;

    return read && fields ? { ...all, ...read(fields) } : all;
  }, {});
}

/**
 * Karta termínu od řemeslníka (#1600): nabídka (#1599), přesun (#1601) a zrušení či stažení nabídky (#1602) jsou řetěz
 * kroků. Karta ukáže komu zpráva odejde, čas (u nabídky nabízený, u přesunu původní a nový, u zrušení rušený termín,
 * #1978) a znění zprávy tak, jak odejde, i s podpisem řemeslníka na konci. Věta návrhu ze serveru říká jen, co se
 * navrhuje. Řetěz, jehož kroky karta nezná, zůstane jen větou.
 */
export function appointmentFace(input: ProposalAnswer, person: ProposalPerson | null): CommandFace {
  const { kind, time, previous, message, sends } = piecesOf(input);
  if (time === undefined && previous === undefined && message === undefined) return sends === undefined ? {} : { sends };
  const rows = [
    ...(previous === undefined ? [] : [<Fragment key="previous">{alternativeRows(previous.parts, previous.role(kind))}</Fragment>]),
    ...(time === undefined ? [] : [<Fragment key="time">{alternativeRows(time.parts, time.role(kind))}</Fragment>]),
  ];

  return {
    ...(sends === undefined ? {} : { sends }),
    card: {
      ...(person === null ? {} : { lead: [recipientRow(person)] }),
      ...(message === undefined ? {} : { text: person === null ? { title: forCustomer, body: message } : { body: message } }),
      ...(rows.length === 0 ? {} : { rows }),
    },
  };
}
