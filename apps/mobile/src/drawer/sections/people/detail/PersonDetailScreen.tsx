import { useState, type ComponentType, type ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { fullName } from '@/people/names/personNames';
import { calendarDay, dateOf } from '@/time/calendar/calendarDates';
import { DetailHeader, type DetailAction } from '@/ui/headers/detail/DetailHeader';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { recordId } from '../../../records/recordSource';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { useRecordExits, type RecordBack } from '../../../records/detail/useRecordExits';
import { MemorySection, useMemories } from '../../../records/memories/MemorySection';
import { Papers } from '../../../records/papers/Papers';
import type { RecordsState } from '../../../records/useRecords';
import { ReadStatus } from '../../../status/DrawerStatus';
import { peopleSection } from '../peopleSection';
import { PersonBilling, PersonContacts } from './PersonContacts';
import { roleWords } from './personContactRows';
import { OpenJobChapter, PersonChapters, type OpenChapterProps } from './PersonChapters';
import { usePerson, type Person, type PersonState } from './usePerson';
import { useWriteToPerson, type WriteToPerson } from './useWriteToPerson';

const texts = drawerTexts.people.detail;

/**
 * Detail člověka `personId` firmy `companyId` (#288, návrh 11b). „Lidé“ vede do přihrádky Lidé
 * vždycky: je-li pod detailem, zásobník se k ní vrátí, jinak ji detail nahradí. Otevřel-li detail
 * výsledek hledání (`origin`), vede pilulka „Hledání“ zpátky na výsledek. „Do místnosti“ otevře
 * místnost člověka, krok rozdělané kapitoly tutéž místnost zúženou na zakázku. Odejít jde jen
 * jednou, druhé ťuknutí už nic nepošle.
 */
export function PersonDetailScreen({ companyId, personId, origin }: { companyId: string; personId: string; origin?: RecordOrigin | undefined }) {
  const state = usePerson(companyId, personId);
  // K člověku patří i to, co Bára ví o jeho zakázkách (filtr člověka v `memories`).
  const memories = useMemories(companyId, { 'filters[person_id]': personId });
  const [now] = useState(() => new Date());
  const { back, openRoom } = useRecordExits(companyId, origin, peopleSection, texts.back);

  const write = useWriteToPerson(companyId, personId, openRoom);

  return (
    <PersonDetailView
      companyId={companyId}
      state={state}
      memories={memories}
      papers={<Papers companyId={companyId} filters={{ 'filters[person_id]': personId }} now={now} />}
      OpenChapter={OpenJobChapter}
      now={now}
      back={back}
      onOpenRoom={openRoom}
      write={write}
    />
  );
}

type ViewProps = {
  companyId: string;
  state: PersonState;
  /** Co si o člověku Bára pamatuje. */
  memories: RecordsState;
  /** Dokumenty člověka (#2286), i u jeho zakázek; bez dokumentů nekreslí nic. */
  papers: ReactNode;
  /** Karta rozdělané kapitoly (`OpenJobChapter` nad serverem). */
  OpenChapter: ComponentType<OpenChapterProps>;
  /** Kdy se detail otevřel: data z jiného roku, než je letošní, nesou i rok. */
  now: Date;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
  /** Otevře místnost `roomId`, zúženou na zakázku `jobId`, když ji krok nese. */
  onOpenRoom: (roomId: string, jobId?: string) => void;
  /** „Napsat“ u člověka bez místnosti (#2013). */
  write: WriteToPerson;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět, hlavička s avatarem,
 * jménem, místem a odkdy se znají, „Do místnosti“, kapitoly zakázek, dokumenty (#2286) a „Co si pamatuju“. Jméno
 * a iniciála jsou od modelu (#458); bez jména se člověk ukáže identifikátorem, bez iniciály je
 * avatar jen barva. „Do místnosti“ je jen u člověka, který místnost má (`room_id`), ostatní mají „Napsat“, které ji otevře.
 */
export function PersonDetailView({ companyId, state, memories, papers, OpenChapter, now, back, onOpenRoom, write }: ViewProps) {
  const { data: person, loading, failure, retry } = state;
  const roomId = person?.room_id ?? null;

  return (
    <DrawerPage>
      <View style={styles.pill}>
        <HeaderPill kind="back" {...back} />
      </View>
      {person === null ? null : <DetailHeader person={identityOf(person)} context={contextOf(person)} actions={actionsOf(person, onOpenRoom, write)} />}
      {write.failure === null ? null : <InfoStrip kind="warning" message={write.failure} />}
      <ReadStatus loaded={person !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {person === null ? null : (
        <>
          <PersonContacts person={person} />
          <PersonBilling billing={person.billing} />
          <PersonChapters
            companyId={companyId}
            person={person}
            year={now.getFullYear()}
            onOpenJobRoom={roomId === null ? undefined : (jobId) => onOpenRoom(roomId, jobId)}
            OpenChapter={OpenChapter}
          />
          {papers}
          <MemorySection records={memories} now={now} empty={texts.memories.empty} />
        </>
      )}
    </DrawerPage>
  );
}

/** Avatar a jméno do hlavičky: barva podle ID člověka, iniciála od modelu. */
const identityOf = (person: Person) => ({ personId: recordId(person.address), name: fullName(person), initials: person.initial ?? '' });

/** Role, kde s ním řemeslník dělá (místo nejnovější zakázky) a odkdy ho zná („Zákazník · Na Ořechovce 14 · od 2024“); když neví ani jedno, nic. */
function contextOf({ jobs, created_at, roles }: Person): string | undefined {
  const place = jobs.find(({ job_site_address }) => job_site_address !== null)?.job_site_address;
  const roleLine = roleWords({ roles }).join(', ');
  const parts = [roleLine === '' ? undefined : roleLine, place, created_at === null ? undefined : texts.since(calendarDay(dateOf(created_at)).year)].filter((part) => part !== undefined && part !== null);

  return parts.length === 0 ? undefined : parts.join(' · ');
}

/** „Do místnosti“, když člověk místnost má, jinak „Napsat“, které ji otevře (server řekne, když mu napsat nejde). */
function actionsOf({ room_id }: Person, onOpenRoom: ViewProps['onOpenRoom'], write: WriteToPerson): readonly DetailAction[] {
  return room_id === null
    ? [{ label: texts.write.label, icon: 'chatText', onPress: write.run, disabled: write.disabled, busy: write.busy, hint: texts.write.hint }]
    : [{ label: texts.openRoom, icon: 'usersThree', onPress: () => onOpenRoom(room_id) }];
}

const styles = StyleSheet.create({
  pill: { alignItems: 'flex-start' },
});
