import { useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { VISIT_TYPES, type Appointment } from '../../api/schemas';
import { useAuth } from '../../auth/AuthContext';
import { useAppointments, useCreateAppointment, usePatients } from '../../hooks/queries';
import { labelize } from '../../lib/format';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

const schema = z.object({
  patient_id: z.string().regex(/^[1-9]\d*$/, 'Choose a patient'),
  doctor_id: z.string().regex(/^[1-9]\d*$/, 'Choose a doctor'),
  appointment_date: z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/, 'Choose a date and time'),
  visit_type: z.enum(VISIT_TYPES),
  chief_complaint: z.string().trim().max(255, 'Maximum 255 characters'),
  consultation_fee: z
    .string()
    .refine((v) => v === '' || (/^\d+(\.\d{1,2})?$/.test(v) && Number(v) <= 99_999_999.99), 'Enter an amount like 80 or 80.50'),
});
type FormValues = z.infer<typeof schema>;
const FIELDS = Object.keys(schema.shape) as (keyof FormValues)[];

/**
 * The API has no "list doctors" route, so doctor options are collected from existing
 * appointments, plus the logged-in user when they are a doctor.
 */
function useDoctorOptions(): { id: number; name: string }[] {
  const { user } = useAuth();
  const appointments = useAppointments();
  return useMemo(() => {
    const map = new Map<number, string>();
    if (user?.role === 'doctor') map.set(user.id, user.full_name);
    for (const a of appointments.data?.data ?? []) map.set(a.doctor.id, a.doctor.full_name);
    return [...map].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name));
  }, [user, appointments.data]);
}

export function AppointmentForm({ onCreated, onCancel }: { onCreated: (appointment: Appointment) => void; onCancel: () => void }) {
  const patients = usePatients({});
  const doctors = useDoctorOptions();
  const createAppointment = useCreateAppointment();
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { patient_id: '', doctor_id: '', appointment_date: '', visit_type: 'consultation', chief_complaint: '', consultation_fee: '' },
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await createAppointment.mutateAsync({
        patient_id: Number(values.patient_id),
        doctor_id: Number(values.doctor_id),
        appointment_date: values.appointment_date, // clinic local time, sent as typed
        visit_type: values.visit_type,
        chief_complaint: values.chief_complaint,
        consultation_fee: values.consultation_fee === '' ? 0 : Number(values.consultation_fee),
      });
      onCreated(data);
    } catch (error) {
      setFormError(applyApiError(error, setError, FIELDS));
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate>
      <div className="stack">
        <FormAlert message={formError} />
        <div className="form-grid form-grid--2">
          <Field label="Patient" htmlFor="patient_id" required error={errors.patient_id?.message}>
            <select id="patient_id" className="select" aria-invalid={!!errors.patient_id} {...register('patient_id')}>
              <option value="">{patients.isLoading ? 'Loading…' : 'Select a patient'}</option>
              {patients.data?.data.map((p) => (
                <option key={p.id} value={p.id}>{p.full_name} ({p.mrn})</option>
              ))}
            </select>
          </Field>
          <Field
            label="Doctor"
            htmlFor="doctor_id"
            required
            error={errors.doctor_id?.message}
            hint={doctors.length === 0 ? 'No doctors known yet - enter the doctor’s user id' : undefined}
          >
            {doctors.length > 0 ? (
              <select id="doctor_id" className="select" aria-invalid={!!errors.doctor_id} {...register('doctor_id')}>
                <option value="">Select a doctor</option>
                {doctors.map((d) => (
                  <option key={d.id} value={d.id}>{d.name}</option>
                ))}
              </select>
            ) : (
              <input id="doctor_id" type="number" min={1} className="input" aria-invalid={!!errors.doctor_id} {...register('doctor_id')} />
            )}
          </Field>
          <Field label="Date & time (clinic time)" htmlFor="appointment_date" required error={errors.appointment_date?.message}>
            <input id="appointment_date" type="datetime-local" className="input" aria-invalid={!!errors.appointment_date} {...register('appointment_date')} />
          </Field>
          <Field label="Visit type" htmlFor="visit_type" required error={errors.visit_type?.message}>
            <select id="visit_type" className="select" {...register('visit_type')}>
              {VISIT_TYPES.map((v) => (
                <option key={v} value={v}>{labelize(v)}</option>
              ))}
            </select>
          </Field>
          <Field label="Chief complaint" htmlFor="chief_complaint" className="form-grid__full" error={errors.chief_complaint?.message}>
            <input id="chief_complaint" className="input" aria-invalid={!!errors.chief_complaint} {...register('chief_complaint')} />
          </Field>
          <Field label="Consultation fee" htmlFor="consultation_fee" hint="Leave empty for 0" error={errors.consultation_fee?.message}>
            <input id="consultation_fee" inputMode="decimal" className="input" aria-invalid={!!errors.consultation_fee} {...register('consultation_fee')} />
          </Field>
        </div>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Scheduling…' : 'Schedule appointment'}
        </button>
      </div>
    </form>
  );
}
