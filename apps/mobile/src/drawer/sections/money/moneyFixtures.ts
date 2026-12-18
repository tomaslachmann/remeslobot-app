import type { DrawerMoney } from './MoneyContent';

/** Rok „teď“: dny z téhož roku jsou bez roku, ať testy a příběhy nestárnou. */
export const YEAR = new Date().getFullYear();

const day = (month: number, date: number) => `${YEAR}-${String(month).padStart(2, '0')}-${String(date).padStart(2, '0')}`;

export const NOVAK_INVOICE = '0192f0c1-7a3e-7000-8000-0000000000a1';
export const SVOBODA_INVOICE = '0192f0c1-7a3e-7000-8000-0000000000a2';
export const MALY_INVOICE = '0192f0c1-7a3e-7000-8000-0000000000a3';

/** Částky jsou v haléřích: Novák dluží 2 375 Kč, Svoboda 15 130 Kč. */
export const novak: DrawerMoney['debtors'][number] = {
  invoice: `invoices/${NOVAK_INVOICE}`,
  number: '2026000041',
  buyer: 'Novák',
  customer: 'people/p-novak',
  payable: 237500,
  outstanding: 237500,
  due_date: day(12, 11),
  billing_state: 'overdue',
  days_overdue: 7,
  reminders_sent: 2,
  last_reminder_on: day(12, 14),
};

export const svoboda: DrawerMoney['debtors'][number] = {
  invoice: `invoices/${SVOBODA_INVOICE}`,
  number: '2026000042',
  buyer: 'Svoboda',
  customer: 'people/p-svoboda',
  payable: 1513000,
  outstanding: 1513000,
  due_date: day(12, 30),
  billing_state: 'payable',
  days_overdue: null,
  reminders_sent: 0,
  last_reminder_on: null,
};

export const malyPayment: DrawerMoney['recent_payments'][number] = {
  payment: 'payments/pay-1',
  paid_on: day(12, 17),
  amount: 480000,
  currency: 'CZK',
  source: 'manual',
  invoices: [{ invoice: `invoices/${MALY_INVOICE}`, number: '2026000038', buyer: 'Malý', customer: 'people/p-maly', allocated: 480000 }],
};

export const dvorakPayment: DrawerMoney['recent_payments'][number] = {
  payment: 'payments/pay-2',
  paid_on: day(12, 12),
  amount: 690000,
  currency: 'CZK',
  source: 'bank',
  invoices: [
    { invoice: 'invoices/i-4', number: '2026000030', buyer: 'Dvořák', customer: 'people/p-dvorak', allocated: 400000 },
    { invoice: 'invoices/i-5', number: '2026000031', buyer: null, customer: 'people/p-dvorak', allocated: 290000 },
  ],
};

/** Prosinec: vyfakturováno 58 530 Kč, zaplaceno 41 025 Kč, čeká 15 130 Kč, po splatnosti 2 375 Kč, náklady 12 300 Kč. */
export const money: DrawerMoney = {
  month: {
    month: `${YEAR}-12`,
    from: day(12, 1),
    to: day(12, 31),
    currency: 'CZK',
    invoiced: 5853000,
    paid: 4102500,
    waiting: 1513000,
    overdue: 237500,
    invoices_count: 4,
    costs: { spent: 1230000, count: 3 },
  },
  debtors: [novak, svoboda],
  recent_payments: [malyPayment, dvorakPayment],
};

/** Nic nevystaveno, nezaplaceno ani nenakoupeno. */
export const noMoney: DrawerMoney = {
  month: { ...money.month, invoiced: 0, paid: 0, waiting: 0, overdue: 0, invoices_count: 0, costs: { spent: 0, count: 0 } },
  debtors: [],
  recent_payments: [],
};
