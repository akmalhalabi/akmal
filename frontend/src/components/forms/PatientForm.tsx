import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import type { PatientDetail } from '../../api/schemas';
import { useCreatePatient } from '../../hooks/queries';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

// Same rules as the API (POST /api/patients), so most errors are caught before sending.
const optional = (max: number) => z.string().trim().max(max, `Maximum ${max} characters`);
const schema = z.object({
  mrn: z.string().trim().min(1, 'MRN is required').max(32, 'Maximum 32 characters'),
  first_name: z.string().trim().min(1, 'First name is required').max(80, 'Maximum 80 characters'),
  last_name: z.string().trim().min(1, 'Last name is required').max(80, 'Maximum 80 characters'),
  dob: z.string().refine((v) => v === '' || /^\d{4}-\d{2}-\d{2}$/.test(v), 'Use the format YYYY-MM-DD'),
  gender: z.enum(['', 'M', 'F', 'O']),
  phone: optional(32).refine((v) => v === '' || /^\+?[0-9-]{7,18}$/.test(v), 'Use 7–18 digits; only + and - allowed'),
  email: optional(150).refine((v) => v === '' || /^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/i.test(v), 'Enter a valid email'),
  address: optional(1000),
  insurance_provider: optional(100),
  insurance_policy_no: optional(64),
  national_id: optional(32),
});
type FormValues = z.infer<typeof schema>;

const FIELDS = Object.keys(schema.shape) as (keyof FormValues)[];
const EMPTY: FormValues = {
  mrn: '', first_name: '', last_name: '', dob: '', gender: '', phone: '', email: '',
  address: '', insurance_provider: '', insurance_policy_no: '', national_id: '',
};

export function PatientForm({ onCreated, onCancel }: { onCreated: (patient: PatientDetail) => void; onCancel: () => void }) {
  const createPatient = useCreatePatient();
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, setError, reset, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: EMPTY,
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await createPatient.mutateAsync(values);
      reset(EMPTY); // do not keep the national ID in memory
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
          <Field label="MRN" htmlFor="mrn" required error={errors.mrn?.message}>
            <input id="mrn" className="input" aria-invalid={!!errors.mrn} {...register('mrn')} />
          </Field>
          <Field label="Date of birth" htmlFor="dob" error={errors.dob?.message}>
            <input id="dob" type="date" className="input" aria-invalid={!!errors.dob} {...register('dob')} />
          </Field>
          <Field label="First name" htmlFor="first_name" required error={errors.first_name?.message}>
            <input id="first_name" className="input" autoComplete="off" aria-invalid={!!errors.first_name} {...register('first_name')} />
          </Field>
          <Field label="Last name" htmlFor="last_name" required error={errors.last_name?.message}>
            <input id="last_name" className="input" autoComplete="off" aria-invalid={!!errors.last_name} {...register('last_name')} />
          </Field>
          <Field label="Gender" htmlFor="gender" error={errors.gender?.message}>
            <select id="gender" className="select" {...register('gender')}>
              <option value="">Not specified</option>
              <option value="M">Male</option>
              <option value="F">Female</option>
              <option value="O">Other</option>
            </select>
          </Field>
          <Field label="Phone" htmlFor="phone" hint="e.g. +65-0000-0000" error={errors.phone?.message}>
            <input id="phone" type="tel" className="input" autoComplete="off" aria-invalid={!!errors.phone} {...register('phone')} />
          </Field>
          <Field label="Email" htmlFor="email" className="form-grid__full" error={errors.email?.message}>
            <input id="email" type="email" className="input" autoComplete="off" aria-invalid={!!errors.email} {...register('email')} />
          </Field>
          <Field label="Address" htmlFor="address" className="form-grid__full" error={errors.address?.message}>
            <textarea id="address" className="textarea" aria-invalid={!!errors.address} {...register('address')} />
          </Field>
          <Field label="Insurance provider" htmlFor="insurance_provider" error={errors.insurance_provider?.message}>
            <input id="insurance_provider" className="input" {...register('insurance_provider')} />
          </Field>
          <Field label="Policy number" htmlFor="insurance_policy_no" hint="Saved but not shown again" error={errors.insurance_policy_no?.message}>
            <input id="insurance_policy_no" className="input" autoComplete="off" {...register('insurance_policy_no')} />
          </Field>
          <Field label="National ID" htmlFor="national_id" className="form-grid__full" hint="Write-only: saved securely, never displayed again" error={errors.national_id?.message}>
            <input id="national_id" className="input" autoComplete="off" spellCheck={false} {...register('national_id')} />
          </Field>
        </div>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Saving…' : 'Create patient'}
        </button>
      </div>
    </form>
  );
}
