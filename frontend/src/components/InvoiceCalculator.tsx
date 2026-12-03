import { useState } from 'react';
import { useInvoicePreview } from '../hooks/queries';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import { formatMoney } from '../lib/format';
import { Field } from './Field';
import { ErrorState } from './States';

const toNumber = (value: string): number | null => (/^\d+(\.\d{1,2})?$/.test(value.trim()) ? Number(value) : null);

/** Live total from POST /api/invoices/preview-total. Nothing is saved. */
export function InvoiceCalculator() {
  const [subtotal, setSubtotal] = useState('');
  const [discount, setDiscount] = useState('');
  const [insurance, setInsurance] = useState('');

  const input = useDebouncedValue({
    subtotal: toNumber(subtotal) ?? 0,
    discount_percent: Math.min(toNumber(discount) ?? 0, 100),
    insurance_coverage: toNumber(insurance) ?? 0,
  });
  const preview = useInvoicePreview(input, toNumber(subtotal) !== null);
  const result = preview.data?.data;

  return (
    <div className="stack">
      <div className="form-grid form-grid--2">
        <Field label="Subtotal" htmlFor="calc-subtotal" required>
          <input id="calc-subtotal" inputMode="decimal" className="input" value={subtotal} onChange={(e) => setSubtotal(e.target.value)} />
        </Field>
        <Field label="Discount %" htmlFor="calc-discount" hint="0 – 100">
          <input id="calc-discount" inputMode="decimal" className="input" value={discount} onChange={(e) => setDiscount(e.target.value)} />
        </Field>
        <Field label="Insurance coverage" htmlFor="calc-insurance" className="form-grid__full">
          <input id="calc-insurance" inputMode="decimal" className="input" value={insurance} onChange={(e) => setInsurance(e.target.value)} />
        </Field>
      </div>
      {preview.isError && <ErrorState error={preview.error} />}
      {result && (
        <dl className="detail-grid">
          <div><dt>Discount</dt><dd>{formatMoney(result.discount_amount)}</dd></div>
          <div><dt>Tax ({Math.round(result.tax_rate * 100)}%)</dt><dd>{formatMoney(result.tax_amount)}</dd></div>
          <div><dt>Insurance</dt><dd>−{formatMoney(result.insurance_coverage)}</dd></div>
          <div>
            <dt>Total due</dt>
            <dd className={result.total_due < 0 ? 'text-danger table__strong' : 'table__strong'}>{formatMoney(result.total_due)}</dd>
          </div>
        </dl>
      )}
    </div>
  );
}
