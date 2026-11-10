import { useLocalSearchParams } from 'expo-router';
import { DrawerSearchScreen } from '@/drawer/search/result/DrawerSearchScreen';

/** Výsledek hledání `search` v šuplíku firmy `company` (`/companies/{company}/drawer/searches/{search}`), #849. */
export default function DrawerSearchRoute() {
  const { company, search } = useLocalSearchParams<{ company: string; search: string }>();

  return <DrawerSearchScreen key={`${company}/${search}`} companyId={company} searchId={search} />;
}
