import { z } from 'zod';

/* Enums -------------------------------------------------------------------------------------- */
export const PATIENT_STATUSES = ['active', 'inactive', 'pending', 'archived'] as const;
export const APPOINTMENT_STATUSES = ['scheduled', 'completed', 'cancelled', 'no_show'] as const;
export const VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'] as const;
export const INVOICE_STATUSES = ['unpaid', 'partial', 'paid', 'void'] as const;
export const GENDERS = ['M', 'F', 'O'] as const;

export type PatientStatus = (typeof PATIENT_STATUSES)[number];
export type AppointmentStatus = (typeof APPOINTMENT_STATUSES)[number];
export type VisitType = (typeof VISIT_TYPES)[number];
export type InvoiceStatus = (typeof INVOICE_STATUSES)[number];

/* Shared ------------------------------------------------------------------------------------- */
const id = z.number().int().positive();
const money = z.number();
const nullableText = z.string().nullable();
const patientRef = z.object({ id, mrn: z.string(), full_name: z.string() });

/* Health & auth ------------------------------------------------------------------------------ */
export const healthSchema = z.object({
  status: z.enum(['ok', 'unavailable']),
  database: z.string(),
});

export const userSchema = z.object({
  id,
  tenant_id: id,
  username: z.string(),
  full_name: z.string(),
  role: z.string(), // admin | doctor | receptionist
});

export const loginResponseSchema = z.object({
  token_type: z.literal('Bearer'),
  access_token: z.string().min(1),
  expires_in: z.number().int().nonnegative(),
  expires_at: z.string(),
  user: userSchema,
});

export const meResponseSchema = z.object({
  data: userSchema.extend({ expires_at: z.string() }),
});

/* Patients ----------------------------------------------------------------------------------- */
export const patientSchema = z.object({
  id,
  mrn: z.string(),
  first_name: z.string(),
  last_name: z.string(),
  full_name: z.string(),
  dob: nullableText,
  gender: nullableText,
  phone: nullableText,
  email: nullableText,
  insurance_provider: nullableText,
  status: z.enum(PATIENT_STATUSES),
});

export const patientDetailSchema = patientSchema.extend({
  address: nullableText,
  created_at: nullableText,
  updated_at: nullableText,
});

export const patientListResponseSchema = z.object({
  data: z.array(patientSchema),
  meta: z.object({ count: z.number().int(), active: z.number().int(), pending: z.number().int() }),
});

export const patientResponseSchema = z.object({ data: patientDetailSchema });

/* Appointments ------------------------------------------------------------------------------- */
export const appointmentSchema = z.object({
  id,
  appointment_date: z.string(), // clinic local time "YYYY-MM-DD HH:MM:SS"
  duration_minutes: z.number().int(),
  visit_type: z.enum(VISIT_TYPES),
  status: z.enum(APPOINTMENT_STATUSES),
  chief_complaint: nullableText,
  consultation_fee: money,
  patient: patientRef,
  doctor: z.object({ id, full_name: z.string() }),
});

export const appointmentListResponseSchema = z.object({
  data: z.array(appointmentSchema),
  meta: z.object({ count: z.number().int() }),
});

export const appointmentResponseSchema = z.object({ data: appointmentSchema });

/* Invoices & payments ------------------------------------------------------------------------ */
export const invoiceSchema = z.object({
  id,
  invoice_no: z.string(),
  appointment_id: id.nullable(),
  subtotal: money,
  discount_percent: z.number(),
  insurance_coverage: money,
  tax_amount: money,
  total_due: money,
  amount_paid: money,
  balance: money,
  payment_method: nullableText,
  status: z.enum(INVOICE_STATUSES),
  issued_date: z.string(),
  paid_at: nullableText,
  patient: patientRef,
});

export const invoiceListResponseSchema = z.object({
  data: z.array(invoiceSchema),
  meta: z.object({ count: z.number().int() }),
});

export const invoicePreviewResponseSchema = z.object({
  data: z.object({
    subtotal: money,
    discount_amount: money,
    insurance_coverage: money,
    tax_amount: money,
    total_due: money, // can be negative
    tax_rate: z.number(),
  }),
});

export const paymentResponseSchema = z.object({
  data: z.object({
    invoice_id: id,
    reference_no: z.string(),
    amount: money,
    amount_paid: money,
    status: z.enum(INVOICE_STATUSES),
  }),
});

/* Reports ------------------------------------------------------------------------------------ */
export const revenueReportResponseSchema = z.object({
  data: z.object({
    from: nullableText,
    to: nullableText,
    total_billed: money,
    total_collected: money,
    outstanding: money,
    doctors: z.array(
      z.object({
        doctor: z.string(),
        billed: money,
        collected: money,
        invoices: z.array(z.string()),
      }),
    ),
  }),
});

/* Types used by components ------------------------------------------------------------------- */
export type User = z.infer<typeof userSchema>;
export type Patient = z.infer<typeof patientSchema>;
export type PatientDetail = z.infer<typeof patientDetailSchema>;
export type Appointment = z.infer<typeof appointmentSchema>;
export type Invoice = z.infer<typeof invoiceSchema>;
export type InvoicePreview = z.infer<typeof invoicePreviewResponseSchema>['data'];
export type PaymentResult = z.infer<typeof paymentResponseSchema>['data'];
export type RevenueReport = z.infer<typeof revenueReportResponseSchema>['data'];
