import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { forAssistant, useAssistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { AgreementsPart, AgreementsPartProps, DrawerAgreements } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.autonomy;

const known = <Word,>(words: Readonly<Record<string, Word>>, code: string) => (Object.hasOwn(words, code) ? words[code] : undefined);

type Level = { readonly area: string; readonly title: string; readonly value: string | ByAssistant; readonly notYet: boolean };

/** Úrovně, které aplikace umí říct, v pořadí ze serveru; oblast nebo úroveň, kterou nezná (novější server), se přeskočí. */
function levelsOf({ autonomy }: DrawerAgreements): readonly Level[] {
  return autonomy.flatMap(({ area, level, allows }) => {
    const title = known(texts.areas, area);
    const value = known(texts.levels, level);

    return title === undefined || value === undefined ? [] : [{ area, title, value, notYet: !allows && level !== 'ask' }];
  });
}

/**
 * Co smí Bára sama (#1446, návrh 33a): oblast a úroveň z dohod firmy o samostatnosti, jak je pošle server.
 * Oblast bez dohody server pošle s úrovní „zeptá se“ (ask); když neposlal jedinou (starší server), je oddíl „Na všechno se ptám“.
 * Úroveň, která dnes nic nepovolí (`allows: false`), to řekne pod oblastí. Když server něco poslal, ale nic z toho
 * aplikace nezná, oddíl se neukáže: nemá tvrdit opak dat.
 */
function AutonomyBody({ agreements, onChange }: AgreementsPartProps) {
  const assistant = useAssistant();
  const levels = levelsOf(agreements);
  if (agreements.autonomy.length === 0) return <EmptyState {...texts.empty(assistant)} />;

  return (
    <RowGroup>
      {levels.map(({ area, title, value, notYet }) => (
        <ListRow key={area} title={title} {...(notYet ? { subtitle: texts.notYet } : {})} trailing={{ kind: 'value', text: forAssistant(value, assistant) }} action={{ label: agreementsTexts.change, onPress: onChange }} />
      ))}
    </RowGroup>
  );
}

export const autonomyPart: AgreementsPart = { name: 'autonomy', title: texts.title, shown: (agreements) => agreements.autonomy.length === 0 || levelsOf(agreements).length > 0, Body: AutonomyBody };
