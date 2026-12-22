import { exportTexts } from './exportTexts';
import type { CompanyExport } from './exportSource';

/** Co udělá ťuknutí na kartu: stáhne hotový ZIP, spustí nový export, nebo nic (už se pracuje). */
export type ExportStep = 'share' | 'start' | 'wait';

/** Podoba karty nad jedním stavem exportu; `status` `undefined` nechá na kartě její klidovou větu. */
export type ExportView = { readonly status: string | undefined; readonly action: string; readonly step: ExportStep };

/** Firma ještě žádný export neměla. */
export const noExportView: ExportView = { status: undefined, action: exportTexts.download, step: 'start' };

/** Registr podob podle stavu exportu z kontraktu. */
export const exportViews: Record<CompanyExport['state'], (found: CompanyExport) => ExportView> = {
  preparing: () => ({ status: exportTexts.preparing, action: exportTexts.download, step: 'wait' }),
  ready: ({ missing }) => ({ status: missing > 0 ? `${exportTexts.ready} ${exportTexts.missing}` : exportTexts.ready, action: exportTexts.download, step: 'share' }),
  expired: () => ({ status: exportTexts.expired, action: exportTexts.prepareAgain, step: 'start' }),
  failed: () => ({ status: exportTexts.failed, action: exportTexts.prepareAgain, step: 'start' }),
};
