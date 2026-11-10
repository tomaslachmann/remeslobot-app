import { useLocalSearchParams } from 'expo-router';
import { originOf } from '@/drawer/records/row/recordOrigin';
import { JobDetailScreen } from '@/drawer/sections/jobs/detail/JobDetailScreen';

/** Detail zakázky `job` firmy `company` (`/companies/{company}/drawer/jobs/{job}`), #914. */
export default function JobDetailRoute() {
  const { company, job, from } = useLocalSearchParams<{ company: string; job: string; from?: string }>();

  return <JobDetailScreen key={`${company}/${job}`} companyId={company} jobId={job} origin={originOf(from)} />;
}
