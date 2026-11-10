import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { PersonDetailScreen } from '@/drawer/sections/people/detail/PersonDetailScreen';

/** Detail člověka `person` firmy `company` (`/companies/{company}/drawer/people/{person}`), #288. */
export default function PersonDetailRoute() {
  const { company, person, from } = useLocalSearchParams<{ company: string; person: string; from?: string }>();

  return <PersonDetailScreen key={`${company}/${person}`} companyId={company} personId={person} origin={originOf(from)} />;
}
