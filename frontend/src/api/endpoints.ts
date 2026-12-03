import { apiBlob, apiJson } from './client';
import {
  appointmentListResponseSchema,
  appointmentResponseSchema,
  healthSchema,
  invoiceListResponseSchema,
  invoicePreviewResponseSchema,
  loginResponseSchema,
  meResponseSchema,
  patientListResponseSchema,
  patientResponseSchema,
  paymentResponseSchema,
  revenueReportResponseSchema,
  type AppointmentStatus,
  type InvoiceStatus,
  type PatientStatus,
  type VisitType,
} from './schemas';

/* Request bodies ----------------------------------------------------------------------------- */
export interface NewPatientInput {
  mrn: string;
  first_name: string;
  last_name: string;
  dob?: string;
  gender?: 'M' | 'F' | 'O' | '';
  phone?: string;
  email?: string;
  address?: string;
  insurance_provider?: string;
  insurance_policy_no?: string;
  national_id?: string; // write-only: never returned by the API
}

export interface NewAppointmentInput {
  patient_id: number;
  doctor_id: number;
  appointment_date: string; // clinic local time, e.g. "2026-12-02T09:30"
  visit_type: VisitType;
  chief_complaint?: string;
  consultation_fee?: number;
}

export interface InvoicePreviewInput {
  subtotal: number;
  discount_percent?: number;
  insurance_coverage?: number;
}

export interface PaymentInput {
  amount: number;
  payment_method: string; // e.g. "cash", "card", "bank_transfer" - NEVER card numbers
}

export interface DateRange {
  from?: string; // YYYY-MM-DD - send both or neither
  to?: string;
}

/* One function per API route ----------------------------------------------------------------- */
export const api = {
  health: () => apiJson('/api/health', healthSchema, { auth: false }),

  login: (username: string, password: string) =>
    apiJson('/api/login', loginResponseSchema, { method: 'POST', body: { username, password }, auth: false }),

  me: (signal?: AbortSignal) => apiJson('/api/me', meResponseSchema, { signal }),

  patients: (filters: { q?: string; status?: PatientStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/patients', patientListResponseSchema, { query: filters, signal }),

  patient: (id: number, signal?: AbortSignal) => apiJson(`/api/patients/${id}`, patientResponseSchema, { signal }),

  createPatient: (input: NewPatientInput) =>
    apiJson('/api/patients', patientResponseSchema, { method: 'POST', body: input }),

  appointments: (filters: { status?: AppointmentStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/appointments', appointmentListResponseSchema, { query: filters, signal }),

  createAppointment: (input: NewAppointmentInput) =>
    apiJson('/api/appointments', appointmentResponseSchema, { method: 'POST', body: input }),

  invoices: (filters: { status?: InvoiceStatus | '' }, signal?: AbortSignal) =>
    apiJson('/api/invoices', invoiceListResponseSchema, { query: filters, signal }),

  previewInvoice: (input: InvoicePreviewInput) =>
    apiJson('/api/invoices/preview-total', invoicePreviewResponseSchema, { method: 'POST', body: input }),

  recordPayment: (invoiceId: number, input: PaymentInput) =>
    apiJson(`/api/invoices/${invoiceId}/payments`, paymentResponseSchema, { method: 'POST', body: input }),

  revenue: (range: DateRange, signal?: AbortSignal) =>
    apiJson('/api/reports/revenue', revenueReportResponseSchema, { query: { ...range }, signal }),

  revenueCsv: (range: DateRange) => apiBlob('/api/reports/revenue', { query: { ...range, format: 'csv' } }),
};
