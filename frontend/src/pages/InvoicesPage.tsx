import { useState } from 'react';
import { Calculator, CircleCheck } from 'lucide-react';
import { INVOICE_STATUSES, type Invoice, type InvoiceStatus, type PaymentResult } from '../api/schemas';
import { Person } from '../components/Avatar';
import { PaymentForm } from '../components/forms/PaymentForm';
import { InvoiceCalculator } from '../components/InvoiceCalculator';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { useInvoices } from '../hooks/queries';
import { formatDate, formatMoney, labelize } from '../lib/format';

export function InvoicesPage() {
  const [status, setStatus] = useState<InvoiceStatus | ''>('');
  const [paying, setPaying] = useState<Invoice | null>(null);
  const [receipt, setReceipt] = useState<PaymentResult | null>(null);
  const [calculatorOpen, setCalculatorOpen] = useState(false);
  const invoices = useInvoices({ status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Billing</h2>
          <p className="page__subtitle">Highest amount first.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCalculatorOpen(true)}>
            <Calculator size={16} aria-hidden="true" /> Invoice calculator
          </button>
        </div>
      </div>

      {receipt && (
        <div className="alert alert--success" role="status" style={{ marginBottom: 16 }}>
          <CircleCheck size={16} aria-hidden="true" />
          <span>
            Payment {receipt.reference_no} recorded: {formatMoney(receipt.amount)}. Invoice is now <strong>{labelize(receipt.status)}</strong>.
          </span>
        </div>
      )}

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Invoices</h3>
          <select aria-label="Status" className="select" value={status} onChange={(e) => setStatus(e.target.value as InvoiceStatus | '')}>
            <option value="">All statuses</option>
            {INVOICE_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
          </select>
        </header>
        <div className="panel__body panel__body--flush">
          {invoices.isLoading && <LoadingState />}
          {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
          {invoices.data && (invoices.data.data.length === 0 ? <EmptyState message="No invoices found." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Invoice</th><th>Patient</th><th>Issued</th><th className="table__num">Total</th><th className="table__num">Balance</th><th>Status</th><th><span className="visually-hidden">Actions</span></th></tr>
                </thead>
                <tbody>
                  {invoices.data.data.map((invoice) => (
                    <tr key={invoice.id}>
                      <td className="table__mono">{invoice.invoice_no}</td>
                      <td><Person name={invoice.patient.full_name} detail={invoice.patient.mrn} /></td>
                      <td className="nowrap">{formatDate(invoice.issued_date)}</td>
                      <td className="table__num">{formatMoney(invoice.total_due)}</td>
                      <td className="table__num">{formatMoney(invoice.balance)}</td>
                      <td><StatusBadge status={invoice.status} /></td>
                      <td className="text-right">
                        {/* The API does not block payments on void invoices, so the UI must. */}
                        {invoice.status !== 'void' && invoice.balance > 0 && (
                          <button type="button" className="btn btn--secondary btn--sm" onClick={() => { setReceipt(null); setPaying(invoice); }}>
                            Record payment
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {calculatorOpen && (
        <Modal title="Invoice calculator" size="sm" onClose={() => setCalculatorOpen(false)}>
          <p className="muted" style={{ marginBottom: 16 }}>Preview a total before billing. Nothing is saved.</p>
          <InvoiceCalculator />
        </Modal>
      )}

      {paying && (
        <Modal title="Record payment" size="sm" onClose={() => setPaying(null)}>
          <PaymentForm
            invoice={paying}
            onCancel={() => setPaying(null)}
            onDone={(result) => { setPaying(null); setReceipt(result); }}
          />
        </Modal>
      )}
    </>
  );
}
