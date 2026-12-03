import { useState } from 'react';
import { Plus } from 'lucide-react';
import { APPOINTMENT_STATUSES, type AppointmentStatus } from '../api/schemas';
import { AppointmentForm } from '../components/forms/AppointmentForm';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { useAppointments } from '../hooks/queries';
import { formatClinicDateTime, formatMoney, labelize } from '../lib/format';

export function AppointmentsPage() {
  const [status, setStatus] = useState<AppointmentStatus | ''>('');
  const [creating, setCreating] = useState(false);
  const appointments = useAppointments({ status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Appointments</h2>
          <p className="page__subtitle">Newest first. Times are clinic time.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCreating(true)}>
            <Plus size={16} aria-hidden="true" /> New appointment
          </button>
        </div>
      </div>

      <div className="toolbar">
        <label htmlFor="appt-status" className="visually-hidden">Status</label>
        <select id="appt-status" className="select" value={status} onChange={(e) => setStatus(e.target.value as AppointmentStatus | '')}>
          <option value="">All statuses</option>
          {APPOINTMENT_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
        </select>
        {appointments.data && <span className="muted">{appointments.data.meta.count} appointments</span>}
      </div>

      <section className="panel">
        <div className="panel__body panel__body--flush">
          {appointments.isLoading && <LoadingState />}
          {appointments.isError && <ErrorState error={appointments.error} onRetry={() => void appointments.refetch()} />}
          {appointments.data && (appointments.data.data.length === 0 ? <EmptyState message="No appointments found." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Date &amp; time</th><th>Patient</th><th>Doctor</th><th>Visit</th><th>Complaint</th><th className="table__num">Fee</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {appointments.data.data.map((a) => (
                    <tr key={a.id}>
                      <td className="nowrap">{formatClinicDateTime(a.appointment_date)}</td>
                      <td>
                        <span className="table__strong">{a.patient.full_name}</span>
                        <div className="table__muted table__mono">{a.patient.mrn}</div>
                      </td>
                      <td>{a.doctor.full_name}</td>
                      <td className="nowrap" style={{ textTransform: 'capitalize' }}>{labelize(a.visit_type)}</td>
                      <td className="table__muted">{a.chief_complaint ?? '—'}</td>
                      <td className="table__num">{formatMoney(a.consultation_fee)}</td>
                      <td><StatusBadge status={a.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {creating && (
        <Modal title="New appointment" onClose={() => setCreating(false)}>
          <AppointmentForm onCancel={() => setCreating(false)} onCreated={() => setCreating(false)} />
        </Modal>
      )}
    </>
  );
}
