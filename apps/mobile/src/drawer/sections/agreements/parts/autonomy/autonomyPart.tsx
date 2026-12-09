import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import type { AgreementsPart, AgreementsPartProps } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.autonomy;

const known = (words: Readonly<Record<string, string>>, code: string) => (Object.hasOwn(words, code) ? words[code] : undefined);

/**
 * Co smí Bára sama (#1446, návrh 33a): oblast a úroveň z dohod firmy o samostatnosti, jak je pošle server.
 * Oblast bez dohody server neposílá, Bára se v ní zeptá; bez jediné je oddíl „Na všechno se ptám“. Úroveň,
 * která dnes nic nepovolí (`allows: false`), to řekne pod oblastí. Oblast nebo úroveň, kterou aplikace nezná
 * (novější server), se přeskočí.
 */
function AutonomyBody({ agreements, onChange }: AgreementsPartProps) {
  const rows = agreements.autonomy.flatMap(({ area, level, allows }) => {
    const title = known(texts.areas, area);
    const value = known(texts.levels, level);
    if (title === undefined || value === undefined) return [];
    const notYet = !allows && level !== 'ask';

    return [<ListRow key={area} title={title} {...(notYet ? { subtitle: texts.notYet } : {})} trailing={{ kind: 'value', text: value }} action={{ label: agreementsTexts.change, onPress: onChange }} />];
  });

  return rows.length === 0 ? <EmptyState {...texts.empty} /> : <RowGroup>{rows}</RowGroup>;
}

export const autonomyPart: AgreementsPart = { title: texts.title, Body: AutonomyBody };
