import { useLocalSearchParams } from 'expo-router';
import { DrawerEntryScreen } from '@/drawer/entry/DrawerEntryScreen';

/** Vstup do šuplíku firmy `company` (`/companies/{company}/drawer`), #878: list přes rozhovor. */
export default function DrawerEntryRoute() {
  const { company } = useLocalSearchParams<{ company: string }>();

  return <DrawerEntryScreen key={company} companyId={company} />;
}
