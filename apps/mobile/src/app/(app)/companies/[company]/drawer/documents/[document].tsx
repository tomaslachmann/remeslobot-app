import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { DocumentDetailScreen } from '@/drawer/sections/documents/detail/DocumentDetailScreen';

/** Detail dokladu `document` firmy `company` (`/companies/{company}/drawer/documents/{document}`), #292. */
export default function DocumentDetailRoute() {
  const { company, document, title, subtitle, from } = useLocalSearchParams<{ company: string; document: string; title?: string; subtitle?: string; from?: string }>();

  return <DocumentDetailScreen key={`${company}/${document}`} companyId={company} documentId={document} title={title} subtitle={subtitle} origin={originOf(from)} />;
}
