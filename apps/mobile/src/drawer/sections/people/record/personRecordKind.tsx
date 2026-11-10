import { Avatar } from '@/ui/identity/avatar/Avatar';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { recordId } from '../../../records/recordSource';

/**
 * Záznam člověka: řádek nese vlevo avatar v barvě člověka s iniciálou od modelu (návrh 11a, 11i),
 * v přihrádce Lidé i ve výsledku hledání. Bez iniciály je avatar jen barva; aplikace si ji
 * neodvozuje (ADR 0041, #458).
 */
export const personRecordKind: RecordKindModule = {
  kind: 'people',
  leading: ({ address, title, initial }) => <Avatar kind="person" personId={recordId(address)} name={title} initials={initial ?? ''} size="small" />,
};
