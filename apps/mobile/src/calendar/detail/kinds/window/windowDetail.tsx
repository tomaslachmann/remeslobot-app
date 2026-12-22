import { useRecordDetail } from '@/drawer/records/detail/useRecordDetail';
import { calendarDetailTexts } from '../../calendarDetailTexts';
import { DetailSheet } from '../../DetailSheet';
import { paramOf, type DetailModule, type DetailTargets } from '../../detailModule';
import { windowActions } from './actions/windowActions';
import { windowContent, type WindowData } from './windowContent';

type Target = DetailTargets['window'];

/**
 * Okno firmy `companyId` od `starts_at` do `ends_at`, časy s posunem pásma tak, jak je poslal blok. Klient zakóduje
 * `+` v posunu (`%2B`), jinak by server přečetl mezeru a okno odmítl.
 */
const useWindow = (companyId: string, { starts_at, ends_at }: Target) =>
  useRecordDetail<WindowData>(companyId, ['calendar', 'window', starts_at, ends_at], (api) =>
    api.GET('/companies/{company}/calendar/window', { params: { path: { company: companyId }, query: { starts_at, ends_at } } }),
  );

/** Detail volného okna: štítek „volno“, kdy, jestli ho výloha nabízí, čekající návrhy a akce z `windowActions`. */
function WindowDetail({ companyId, target, onClose }: { companyId: string; target: Target; onClose: () => void }) {
  const read = useWindow(companyId, target);

  const results = windowActions.map((useAction) => useAction({ companyId, data: read.data, onClose }));
  const message = results.find(({ notice }) => notice !== null)?.notice ?? null;
  const content =
    read.data === null
      ? null
      : {
          ...windowContent(read.data),
          decisions: results.flatMap(({ decision }) => (decision === null ? [] : [decision])),
          notice: message === null ? null : ({ kind: 'warning', message } as const),
        };

  return <DetailSheet fallbackTitle={calendarDetailTexts.windowTitle} read={read} content={content} onClose={onClose} />;
}

/**
 * Čas s posunem pásma („2026-11-03T11:00:00+01:00“) v parametru trasy: `+` by dekódování adresy mohlo změnit na mezeru
 * (a server by okno odmítl), proto v adrese stojí `p` („…T11:00:00p01:00“), které se v čase jinak nevyskytuje. Jediné místo převodu.
 */
const toParam = (instant: string) => instant.replace('+', 'p');
const fromParam = (value: string) => value.replace('p', '+');

export const windowDetail: DetailModule<Target> = {
  params: ({ starts_at, ends_at }) => ({ starts_at: toParam(starts_at), ends_at: toParam(ends_at) }),
  targetOf: (params) => {
    const starts_at = paramOf(params, 'starts_at');
    const ends_at = paramOf(params, 'ends_at');

    return starts_at === undefined || ends_at === undefined ? null : { starts_at: fromParam(starts_at), ends_at: fromParam(ends_at) };
  },
  Detail: WindowDetail,
};
