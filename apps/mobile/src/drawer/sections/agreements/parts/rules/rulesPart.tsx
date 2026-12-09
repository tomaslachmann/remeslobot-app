import { calendarDay, dateOf, shortDate } from '@/time/calendar/calendarDates';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import type { AgreementsPart, AgreementsPartProps, DrawerAgreements } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.rules;

type Rule = DrawerAgreements['rules'][number];

/**
 * Pod větou: odkud dohoda je, pro koho platí, od kdy a jestli ji drží kód („z tvé věty · Jan Novák · 3. 9. ·
 * platí natvrdo“). Původ, který aplikace nezná, slovo nemá.
 */
function detailOf({ origin, scope, valid_from: from, enforced }: Rule): string {
  const word = Object.hasOwn(texts.origins, origin) ? texts.origins[origin] : undefined;

  return [word, scope.label, shortDate(calendarDay(dateOf(from))), enforced ? texts.enforced : texts.free].filter((part) => part !== undefined && part !== '').join(' · ');
}

/**
 * Pravidla (#262, návrh 33a): dohody, které teď platí, od nejnovější, každá svou větou beze změny, s původem,
 * rozsahem, začátkem platnosti a tím, jestli ji vynucuje kód, nebo se jí Bára řídí. Mění se a ruší větou Báře:
 * „Změnit“ otevře rozhovor, vypínač tu není (zakladatel 25. 11. 2026).
 */
function RulesBody({ agreements, onChange }: AgreementsPartProps) {
  if (agreements.rules.length === 0) return <EmptyState {...texts.empty} />;

  return (
    <RowGroup>
      {agreements.rules.map((rule) => (
        <ListRow key={rule.rule_version_id} title={texts.sentence(rule.sentence)} subtitle={detailOf(rule)} action={{ label: agreementsTexts.change, onPress: onChange }} />
      ))}
    </RowGroup>
  );
}

export const rulesPart: AgreementsPart = { title: texts.title, Body: RulesBody };
