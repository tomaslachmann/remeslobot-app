import { useLocalSearchParams } from 'expo-router';
import { WholeDrawerScreen } from '@/drawer/whole/WholeDrawerScreen';

/** Celý šuplík firmy `company` (`/companies/{company}/drawer/all`), #878. */
export default function WholeDrawerRoute() {
  const { company } = useLocalSearchParams<{ company: string }>();

  return <WholeDrawerScreen key={company} companyId={company} />;
}
