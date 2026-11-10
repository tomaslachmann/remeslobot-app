import { useRouter } from 'expo-router';
import { useState, type ComponentType } from 'react';
import { StyleSheet, View } from 'react-native';
// TODO(#889): kalendářní pomůcky do sdíleného modulu mimo rozhovor.
import { calendarDay, dateOf } from '@/conversation/blocks/calendar/calendarDates';
import { fullName } from '@/people/names/personNames';
import { DetailHeader, type DetailAction } from '@/ui/headers/detail/DetailHeader';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../../../drawerTexts';
import { DrawerPage } from '../../../page/DrawerPage';
import { recordId } from '../../../records/recordSource';
import type { RecordOrigin } from '../../../records/row/recordOrigin';
import { useRecordBack, type RecordBack } from '../../../records/row/useRecordBack';
import type { RecordsState } from '../../../records/useRecords';
import { ReadStatus } from '../../../status/DrawerStatus';
import { peopleSection } from '../peopleSection';
import { OpenJobChapter, PersonChapters, type OpenChapterProps } from './PersonChapters';
import { PersonMemories, usePersonMemories } from './PersonMemories';
import { usePerson, type Person, type PersonState } from './usePerson';

const texts = drawerTexts.people.detail;

/**
 * Detail člověka `personId` firmy `companyId` (#288, návrh 11b). „Lidé“ vede do přihrádky Lidé
 * vždycky: je-li pod detailem, zásobník se k ní vrátí, jinak ji detail nahradí. Otevřel-li detail
 * výsledek hledání (`origin`), vede pilulka „Hledání“ zpátky na výsledek. „Do místnosti“ otevře
 * místnost člověka, krok rozdělané kapitoly tutéž místnost zúženou na zakázku. Odejít jde jen
 * jednou, druhé ťuknutí už nic nepošle.
 */
export function PersonDetailScreen({ companyId, personId, origin }: { companyId: string; personId: string; origin?: RecordOrigin | undefined }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = usePerson(companyId, personId);
  const memories = usePersonMemories(companyId, personId);
  const [now] = useState(() => new Date());
  const back = useRecordBack(origin, once, {
    label: texts.back,
    title: peopleSection.title,
    leave: () => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: peopleSection.name } }),
  });

  return (
    <PersonDetailView
      companyId={companyId}
      state={state}
      memories={memories}
      OpenChapter={OpenJobChapter}
      now={now}
      back={back}
      onOpenRoom={(room, job) => once(() => router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room, ...(job === undefined ? {} : { job }) } }))()}
    />
  );
}

type ViewProps = {
  companyId: string;
  state: PersonState;
  /** Co si o člověku Bára pamatuje. */
  memories: RecordsState;
  /** Karta rozdělané kapitoly (`OpenJobChapter` nad serverem). */
  OpenChapter: ComponentType<OpenChapterProps>;
  /** Kdy se detail otevřel: data z jiného roku, než je letošní, nesou i rok. */
  now: Date;
  /** Pilulka zpět; kam vede, určuje obrazovka. */
  back: RecordBack;
  /** Otevře místnost `roomId`, zúženou na zakázku `jobId`, když ji krok nese. */
  onOpenRoom: (roomId: string, jobId?: string) => void;
};

/**
 * Podoba detailu nad daty odkudkoli (obrazovka, Storybook): pilulka zpět, hlavička s avatarem,
 * jménem, místem a odkdy se znají, „Do místnosti“, kapitoly zakázek a „Co si pamatuju“. Jméno
 * a iniciála jsou od modelu (#458); bez jména se člověk ukáže identifikátorem, bez iniciály je
 * avatar jen barva. „Do místnosti“ je jen u člověka, který místnost má (`room_id`).
 */
export function PersonDetailView({ companyId, state, memories, OpenChapter, now, back, onOpenRoom }: ViewProps) {
  const { person, loading, failure, retry } = state;
  const roomId = person?.room_id ?? null;

  return (
    <DrawerPage>
      <View style={styles.pill}>
        <HeaderPill kind="back" {...back} />
      </View>
      {person === null ? null : <DetailHeader person={identityOf(person)} context={contextOf(person)} actions={actionsOf(person, onOpenRoom)} />}
      <ReadStatus loaded={person !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {person === null ? null : (
        <>
          <PersonChapters
            companyId={companyId}
            person={person}
            year={now.getFullYear()}
            onOpenJobRoom={roomId === null ? undefined : (jobId) => onOpenRoom(roomId, jobId)}
            OpenChapter={OpenChapter}
          />
          <PersonMemories records={memories} year={now.getFullYear()} />
        </>
      )}
    </DrawerPage>
  );
}

/** Avatar a jméno do hlavičky: barva podle ID člověka, iniciála od modelu. */
const identityOf = (person: Person) => ({ personId: recordId(person.address), name: fullName(person), initials: person.initial ?? '' });

/** Kde s ním řemeslník dělá (místo nejnovější zakázky) a odkdy ho zná („Na Ořechovce 14 · od 2024“). */
function contextOf({ jobs, created_at }: Person): string {
  const place = jobs.find(({ job_site_address }) => job_site_address !== null)?.job_site_address;

  return [place, created_at === null ? undefined : texts.since(calendarDay(dateOf(created_at)).year)].filter((part) => part !== undefined && part !== null).join(' · ');
}

/** „Do místnosti“, když člověk místnost má. */
function actionsOf({ room_id }: Person, onOpenRoom: ViewProps['onOpenRoom']): readonly DetailAction[] {
  return room_id === null ? [] : [{ label: texts.openRoom, icon: 'usersThree', onPress: () => onOpenRoom(room_id) }];
}

const styles = StyleSheet.create({
  pill: { alignItems: 'flex-start' },
});
