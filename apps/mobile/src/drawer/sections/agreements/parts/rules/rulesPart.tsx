import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { dayOf } from '@/time/calendar/dayOf';
import type { AgreementsPart, AgreementsPartProps, DrawerAgreements } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.rules;

type Rule = DrawerAgreements['rules'][number];

/**
 * Pod větou: odkud dohoda je, pro koho platí, od kdy a jestli ji drží kód („z tvé věty · Jan Novák · 3. 9. ·
 * platí natvrdo“). Původ, který aplikace nezná, slovo nemá.
 */
function detailOf({ origin, scope, valid_from: from, enforced }: Rule, year: number): string {
  const word = Object.hasOwn(texts.origins, origin) ? texts.origins[origin] : undefined;

  return [word, scope.label, dayOf(from, year), enforced ? texts.enforced : texts.free].filter((part) => part !== undefined && part !== '').join(' · ');
}

/**
 * Pravidla (#262, návrh 33a): dohody, které teď platí, od nejnovější, každá svou větou beze změny, s původem,
 * rozsahem, začátkem platnosti a tím, jestli ji vynucuje kód, nebo se jí Bára řídí. Mění se větou Báře:
 * „Změnit“ otevře rozhovor. Každá je zaškrtnutá, dokud platí; odškrtnutí se zeptá, jestli ji zrušit (#2538).
 */
function RulesBody({ agreements, onChange, onEnd, now }: AgreementsPartProps) {
  if (agreements.rules.length === 0) return <EmptyState {...texts.empty} />;

  return (
    <RowGroup>
      {agreements.rules.map((rule) => (
        <ListRow key={rule.rule_version_id} title={texts.sentence(rule.sentence)} subtitle={detailOf(rule, now.getFullYear())} checked onPress={() => onEnd(rule.rule_version_id)} action={{ label: agreementsTexts.change, onPress: onChange }} />
      ))}
    </RowGroup>
  );
}

export const rulesPart: AgreementsPart = { name: 'rules', title: texts.title, Body: RulesBody };
