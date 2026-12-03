import { useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import type { Invoice, PaymentResult } from '../../api/schemas';
import { useRecordPayment } from '../../hooks/queries';
import { formatMoney } from '../../lib/format';
import { Field } from '../Field';
import { FormAlert } from '../States';
import { applyApiError } from './applyApiError';

/** Payment method codes. NEVER add card number / CVV inputs: the API rejects card data (PCI DSS). */
const PAYMENT_METHODS = [
  { value: 'cash', label: 'Cash' },
  { value: 'card', label: 'Card (terminal)' },
  { value: 'bank_transfer', label: 'Bank transfer' },
  { value: 'e_wallet', label: 'E-wallet' },
] as const;

type FormValues = { amount: string; payment_method: string };

export function PaymentForm({ invoice, onDone, onCancel }: { invoice: Invoice; onDone: (result: PaymentResult) => void; onCancel: () => void }) {
  const recordPayment = useRecordPayment();
  const [formError, setFormError] = useState<string | null>(null);

  const schema = useMemo(
    () =>
      z.object({
        amount: z
          .string()
          .trim()
          .regex(/^\d+(\.\d{1,2})?$/, 'Enter an amount like 50 or 50.25')
          .refine((v) => Number(v) >= 0.01, 'Amount must be at least 0.01')
          .refine((v) => Number(v) <= invoice.balance, `Amount cannot exceed the balance of ${formatMoney(invoice.balance)}`),
        payment_method: z.string().regex(/^[a-z][a-z_]{1,31}$/, 'Choose a payment method'),
      }),
    [invoice.balance],
  );

  const { register, handleSubmit, setError, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { amount: invoice.balance > 0 ? invoice.balance.toFixed(2) : '', payment_method: 'cash' },
  });

  const onSubmit = handleSubmit(async (values) => {
    setFormError(null);
    try {
      const { data } = await recordPayment.mutateAsync({
        invoiceId: invoice.id,
        input: { amount: Number(values.amount), payment_method: values.payment_method },
      });
      onDone(data);
    } catch (error) {
      // Never auto-retry a payment: the invoice list is refreshed so the user can check the balance.
      setFormError(applyApiError(error, setError, ['amount', 'payment_method']));
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate>
      <div className="stack">
        <p className="muted">
          Invoice <strong>{invoice.invoice_no}</strong> · {invoice.patient.full_name} · Balance{' '}
          <strong>{formatMoney(invoice.balance)}</strong>
        </p>
        <FormAlert message={formError} />
        <Field label="Amount" htmlFor="amount" required error={errors.amount?.message}>
          <input id="amount" inputMode="decimal" className="input" aria-invalid={!!errors.amount} {...register('amount')} />
        </Field>
        <Field label="Payment method" htmlFor="payment_method" required error={errors.payment_method?.message}>
          <select id="payment_method" className="select" {...register('payment_method')}>
            {PAYMENT_METHODS.map((m) => (
              <option key={m.value} value={m.value}>{m.label}</option>
            ))}
          </select>
        </Field>
      </div>
      <div className="form-actions">
        <button type="button" className="btn btn--secondary" onClick={onCancel}>Cancel</button>
        <button type="submit" className="btn btn--primary" disabled={isSubmitting}>
          {isSubmitting ? 'Recording…' : 'Record payment'}
        </button>
      </div>
    </form>
  );
}
