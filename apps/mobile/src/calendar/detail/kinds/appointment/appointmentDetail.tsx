import { useRecordDetail } from '@/drawer/records/detail/useRecordDetail';
import { calendarDetailTexts } from '../../calendarDetailTexts';
import { DetailSheet } from '../../DetailSheet';
import { paramOf, type DetailModule, type DetailTargets } from '../../detailModule';

import { appointmentContent, type AppointmentData } from './appointmentContent';

type Target = DetailTargets['appointment'];

/** Termín `id` firmy `companyId` z API (#605). */
const useAppointment = (companyId: string, id: string) =>
  useRecordDetail<AppointmentData>(companyId, ['calendar', 'appointment', id], (api) =>
    api.GET('/companies/{company}/calendar/appointments/{appointment}', { params: { path: { company: companyId, appointment: id } } }),
  );

/** Detail termínu: nadpis zákazník, štítek stavu, kdy, řádky a „Navigovat“, „Zavolat“. */
function AppointmentDetail({ companyId, target, onClose }: { companyId: string; target: Target; onClose: () => void }) {
  const read = useAppointment(companyId, target.id);

  return <DetailSheet fallbackTitle={calendarDetailTexts.appointmentTitle} read={read} content={read.data === null ? null : appointmentContent(read.data)} onClose={onClose} />;
}

export const appointmentDetail: DetailModule<Target> = {
  params: ({ id }) => ({ id }),
  targetOf: (params) => {
    const id = paramOf(params, 'id');

    return id === undefined ? null : { id };
  },
  Detail: AppointmentDetail,
};
