import type { AppointmentData } from './appointmentContent';

/** Domluvený termín s adresou, telefonem, poznámkou a materiálem (návrh 7f); pro příběhy a testy. */
export const agreedAppointment: AppointmentData = {
  id: 'a-1',
  kind: 'work',
  state: 'agreed',
  parts: [{ starts_at: '2026-11-03T13:00:00+01:00', ends_at: '2026-11-03T14:00:00+01:00' }],
  proposed_by: 'tradesman',
  hold_expires_at: null,
  replaces_appointment_id: null,
  job: { address: 'jobs/j-1', title: 'Podlaha 2026', source: 'manual', job_site_address: 'Na Ořechovce 14, Praha 6' },
  customer: { address: 'people/0192f0c1-7a3e-7000-8000-000000000003', name: 'Jana Horáková', initial: 'H', identifiers: [{ type: 'phone', value: '+420 777 123 456' }] },
  enquiry_note: 'Chce šedý vinyl, i do chodby.',
  company_note: null,
  materials: [{ list: 'Podlaha 2026', text: 'Vinyl šedý, 11 balení', amount: null }],
  quote: null,
  visit: null,
};

/** Týž termín jako podržení zákazníka, které čeká na řemeslníka. */
export const waitingAppointment: AppointmentData = { ...agreedAppointment, state: 'awaiting_tradesman', proposed_by: 'customer', hold_expires_at: '2026-11-02T12:00:00+01:00' };
