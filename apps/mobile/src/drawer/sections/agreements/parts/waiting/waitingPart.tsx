import { faceOf } from '@/conversation/proposals/conversationProposals';
import { calendarDay, dateOf, shortDate } from '@/time/calendar/calendarDates';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import type { AgreementsPart, AgreementsPartProps, DrawerAgreements } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.waiting;

const waitingOf = ({ waiting }: DrawerAgreements) => waiting ?? [];

/**
 * Čeká na tvoje ano (#261, návrh 33b): návrhy dohod, které čekají na řemeslníka, od nejstaršího, každý větou
 * Báry tak, jak ji řekne karta v rozhovoru (`faceOf`), a pod ní od kdy čeká. Odpovídá se v rozhovoru: „Změnit“
 * ho otevře, „Ano“ ani formulář tu nejsou. Návrh, který tahle verze aplikace neumí ukázat, se přeskočí.
 * Oddíl se ukáže, jen když něco čeká (server pak klíč `waiting` vůbec nepošle).
 */
function WaitingBody({ agreements, onChange }: AgreementsPartProps) {
  return (
    <RowGroup>
      {waitingOf(agreements).flatMap((proposal) => {
        const sentence = faceOf(proposal)?.sentence;

        return sentence === undefined
          ? []
          : [<ListRow key={proposal.id} title={sentence} subtitle={texts.since(shortDate(calendarDay(dateOf(proposal.created_at))))} action={{ label: texts.respond, onPress: onChange }} />];
      })}
    </RowGroup>
  );
}

export const waitingPart: AgreementsPart = { name: 'waiting', title: texts.title, shown: (agreements) => waitingOf(agreements).some((proposal) => faceOf(proposal)?.sentence !== undefined), Body: WaitingBody };
