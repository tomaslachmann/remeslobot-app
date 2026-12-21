import { useRecordDetail } from '@/drawer/records/detail/useRecordDetail';
import { calendarDetailTexts } from '../../calendarDetailTexts';
import { DetailSheet } from '../../DetailSheet';
import { paramOf, type DetailModule, type DetailTargets } from '../../detailModule';

type Target = DetailTargets['window'];
import { windowContent, type WindowData } from './windowContent';

/**
 * Okno firmy `companyId` od `starts_at` do `ends_at`, časy s posunem pásma tak, jak je poslal blok. Klient zakóduje
 * `+` v posunu (`%2B`), jinak by server přečetl mezeru a okno odmítl.
 */
const useWindow = (companyId: string, { starts_at, ends_at }: Target) =>
  useRecordDetail<WindowData>(companyId, ['calendar', 'window', starts_at, ends_at], (api) =>
    api.GET('/companies/{company}/calendar/window', { params: { path: { company: companyId }, query: { starts_at, ends_at } } }),
  );

/** Detail volného okna: štítek „volno“, kdy, jestli ho výloha nabízí a čekající návrhy. */
function WindowDetail({ companyId, target, onClose }: { companyId: string; target: Target; onClose: () => void }) {
  const read = useWindow(companyId, target);

  return <DetailSheet fallbackTitle={calendarDetailTexts.windowTitle} read={read} content={read.data === null ? null : windowContent(read.data)} onClose={onClose} />;
}

export const windowDetail: DetailModule<Target> = {
  params: ({ starts_at, ends_at }) => ({ starts_at, ends_at }),
  targetOf: (params) => {
    const starts_at = paramOf(params, 'starts_at');
    const ends_at = paramOf(params, 'ends_at');

    return starts_at === undefined || ends_at === undefined ? null : { starts_at, ends_at };
  },
  Detail: WindowDetail,
};
