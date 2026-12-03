import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { POLL_INTERVAL_MS } from '../config';
import {
  api,
  type DateRange,
  type InvoicePreviewInput,
  type NewAppointmentInput,
  type NewPatientInput,
  type PaymentInput,
} from '../api/endpoints';
import type { AppointmentStatus, InvoiceStatus, PatientStatus } from '../api/schemas';

/** All query keys in one place, so invalidation is consistent. */
export const queryKeys = {
  patients: (filters: { q?: string; status?: PatientStatus | '' }) => ['patients', filters] as const,
  patient: (id: number) => ['patients', 'detail', id] as const,
  appointments: (filters: { status?: AppointmentStatus | '' }) => ['appointments', filters] as const,
  invoices: (filters: { status?: InvoiceStatus | '' }) => ['invoices', filters] as const,
  invoicePreview: (input: InvoicePreviewInput) => ['invoice-preview', input] as const,
  revenue: (range: DateRange) => ['revenue', range] as const,
};

/* Reads -------------------------------------------------------------------------------------- */
export function usePatients(filters: { q?: string; status?: PatientStatus | '' }) {
  return useQuery({
    queryKey: queryKeys.patients(filters),
    queryFn: ({ signal }) => api.patients(filters, signal),
    placeholderData: keepPreviousData, // keep the old list visible while typing
  });
}

export function usePatient(id: number) {
  return useQuery({
    queryKey: queryKeys.patient(id),
    queryFn: ({ signal }) => api.patient(id, signal),
    enabled: Number.isInteger(id) && id > 0,
  });
}

export function useAppointments(filters: { status?: AppointmentStatus | '' } = {}) {
  return useQuery({
    queryKey: queryKeys.appointments(filters),
    queryFn: ({ signal }) => api.appointments(filters, signal),
    refetchInterval: POLL_INTERVAL_MS,
  });
}

export function useInvoices(filters: { status?: InvoiceStatus | '' } = {}) {
  return useQuery({
    queryKey: queryKeys.invoices(filters),
    queryFn: ({ signal }) => api.invoices(filters, signal),
    refetchInterval: POLL_INTERVAL_MS,
  });
}

export function useRevenue(range: DateRange) {
  return useQuery({
    queryKey: queryKeys.revenue(range),
    queryFn: ({ signal }) => api.revenue(range, signal),
  });
}

/** Live invoice total. Disabled until subtotal is a valid number. Nothing is saved. */
export function useInvoicePreview(input: InvoicePreviewInput, enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.invoicePreview(input),
    queryFn: () => api.previewInvoice(input),
    enabled,
    placeholderData: keepPreviousData,
  });
}

/* Writes (never retried automatically) -------------------------------------------------------- */
export function useCreatePatient() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: NewPatientInput) => api.createPatient(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['patients'] }),
  });
}

export function useCreateAppointment() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: NewAppointmentInput) => api.createAppointment(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['appointments'] }),
  });
}

export function useRecordPayment() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ invoiceId, input }: { invoiceId: number; input: PaymentInput }) => api.recordPayment(invoiceId, input),
    onSettled: () => {
      // Refresh even on error: the balance may have changed (see API guide 7.11).
      void queryClient.invalidateQueries({ queryKey: ['invoices'] });
      void queryClient.invalidateQueries({ queryKey: ['revenue'] });
    },
  });
}
