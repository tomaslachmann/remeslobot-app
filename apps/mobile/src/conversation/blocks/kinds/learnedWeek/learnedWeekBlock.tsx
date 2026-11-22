import { ListRow } from '@/ui/drawer/listRow/ListRow';
import type { BlockModule, BlockSlots } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { calendarDay, dateOf, shortDate } from '@/time/calendar/calendarDates';
import { drawerTexts } from '@/drawer/drawerTexts';

type LearnedMemory = BlockSlots<'learned_week'>['memories'][number];
type LearnedAgreement = BlockSlots<'learned_week'>['agreements'][number];

/** Odkud to Bára ví, stejným slovem jako pod pamětí v šuplíku; původ, který aplikace nezná, slovo nemá. */
const originWords: Readonly<Record<string, string>> = drawerTexts.people.detail.memories.origin;

/**
 * Pod větou: o kom nebo o čem paměť je, odkud to Bára ví a kdy si to zapamatovala („Jana Horáková ·
 * od zákazníka · 9. 11.“). Jméno stojí samo, nic se neskloňuje.
 */
function detailOf({ about, origin, remembered_at }: LearnedMemory): string {
  return [about, originWords[origin], shortDate(calendarDay(dateOf(remembered_at)))].filter((part) => part != null).join(' · ');
}

/** Pod větou dohody: že je z návrhu, pro koho platí a od kdy platí („Z mého návrhu · Jana Horáková · 10. 11.“). */
function agreementDetailOf({ scope, agreed_at }: LearnedAgreement): string {
  return [blockTexts.learnedWeek.agreementFromProposal, scope, shortDate(calendarDay(dateOf(agreed_at)))].join(' · ');
}

/**
 * Co se Bára tento týden naučila (#286): nadpis ze šablony, pod ním paměti od nejstarší, každá svou
 * větou beze změny, pak dohody, které z jejího návrhu řemeslník potvrdil (#1222, věta beze změny;
 * klepnutí otevře Dohody, kde jde vypnout), a nakonec odkaz do Dohod, kde je všechno, co se naučila, i s vrácením. Shrnutí
 * přijde jen, když něco přibylo; co Bára mezitím zapomněla, server neposílá.
 * TODO(#295): oddíl „Co se naučila“ v Dohodách; do té doby přihrádka ukáže svůj prázdný stav.
 */
export const learnedWeekBlock: BlockModule<'learned_week'> = ({ memories, agreements }, { openSection }) => ({
  header: { icon: 'handshakeLine', title: blockTexts.learnedWeek.title },
  rows: [
    ...memories.map((memory) => <ListRow key={memory.address} title={memory.text} subtitle={detailOf(memory)} />),
    ...agreements.map((agreement) => (
      <ListRow key={agreement.id} title={agreement.sentence} subtitle={agreementDetailOf(agreement)} onPress={() => openSection('agreements')} />
    )),
    <ListRow key="agreements" title={blockTexts.learnedWeek.inAgreements} onPress={() => openSection('agreements')} />,
  ],
});
