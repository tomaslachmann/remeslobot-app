import { useLocalSearchParams } from 'expo-router';
import { JobDetailScreen } from '@/drawer/sections/jobs/detail/JobDetailScreen';

/** Detail zakázky `job` firmy `company` (`/companies/{company}/drawer/jobs/{job}`), #914. */
export default function JobDetailRoute() {
  const { company, job } = useLocalSearchParams<{ company: string; job: string }>();

  return <JobDetailScreen key={`${company}/${job}`} companyId={company} jobId={job} />;
}
