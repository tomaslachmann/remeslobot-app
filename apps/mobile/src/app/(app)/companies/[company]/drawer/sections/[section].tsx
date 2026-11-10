import { useLocalSearchParams } from 'expo-router';
import { DrawerSectionScreen } from '@/drawer/section/DrawerSectionScreen';

/** Přihrádka `section` šuplíku firmy `company` (`/companies/{company}/drawer/sections/{section}`), #879. */
export default function DrawerSectionRoute() {
  const { company, section } = useLocalSearchParams<{ company: string; section: string }>();

  return <DrawerSectionScreen key={`${company}/${section}`} companyId={company} name={section} />;
}
