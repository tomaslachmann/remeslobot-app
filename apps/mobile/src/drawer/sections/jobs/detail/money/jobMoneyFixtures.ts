import type { JobMoney } from './JobMoneyTiles';

/** Peníze zakázky z `money`, jak je dává server (haléře s DPH): odeslaná nabídka a nic zaplaceno; `extra` přepíše, co příběh nebo test mění. */
export const jobMoneyOf = (extra: Partial<JobMoney> = {}): JobMoney => ({
  currency: 'CZK',
  quote: { address: 'quotes/1', payable_hellers: 1_254_600, state: 'sent' },
  paid_hellers: 0,
  ...extra,
});
