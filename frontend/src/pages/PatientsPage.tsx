import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { Plus, Search } from 'lucide-react';
import { PATIENT_STATUSES, type PatientStatus } from '../api/schemas';
import { PatientForm } from '../components/forms/PatientForm';
import { Person } from '../components/Avatar';
import { Modal } from '../components/Modal';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { usePatients } from '../hooks/queries';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import { formatDate, labelize } from '../lib/format';

export function PatientsPage() {
  const navigate = useNavigate();
  // The search text lives in the URL (?q=...) so the top-bar search box can link here.
  const [params, setParams] = useSearchParams();
  const search = params.get('q') ?? '';
  const setSearch = (value: string) =>
    setParams((current) => {
      const next = new URLSearchParams(current);
      if (value === '') next.delete('q');
      else next.set('q', value);
      return next;
    }, { replace: true });
  const [status, setStatus] = useState<PatientStatus | ''>('');
  const [creating, setCreating] = useState(false);
  const q = useDebouncedValue(search.trim().slice(0, 100));
  const patients = usePatients({ q, status });

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Patients</h2>
          <p className="page__subtitle">Search by first name, last name or exact MRN.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--primary" onClick={() => setCreating(true)}>
            <Plus size={16} aria-hidden="true" /> New patient
          </button>
        </div>
      </div>

      <div className="toolbar">
        <div className="toolbar__search">
          <Search size={16} aria-hidden="true" />
          <label htmlFor="patient-search" className="visually-hidden">Search patients</label>
          <input id="patient-search" className="input" placeholder="Search patients…" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <label htmlFor="patient-status" className="visually-hidden">Status</label>
        <select id="patient-status" className="select" value={status} onChange={(e) => setStatus(e.target.value as PatientStatus | '')}>
          <option value="">All statuses</option>
          {PATIENT_STATUSES.map((s) => <option key={s} value={s}>{labelize(s)}</option>)}
        </select>
        {patients.data && <span className="muted">{patients.data.meta.count} found</span>}
      </div>

      <section className="panel">
        <div className="panel__body panel__body--flush">
          {patients.isLoading && <LoadingState />}
          {patients.isError && <ErrorState error={patients.error} onRetry={() => void patients.refetch()} />}
          {patients.data && (patients.data.data.length === 0 ? <EmptyState message="No patients match your search." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Name</th><th>MRN</th><th>Date of birth</th><th>Phone</th><th>Insurance</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {patients.data.data.map((p) => (
                    <tr key={p.id} className="table__row--link" onClick={() => navigate(`/patients/${p.id}`)}>
                      <td><Person name={p.full_name} /></td>
                      <td className="table__mono">{p.mrn}</td>
                      <td className="nowrap">{formatDate(p.dob)}</td>
                      <td className="nowrap">{p.phone ?? '—'}</td>
                      <td>{p.insurance_provider ?? '—'}</td>
                      <td><StatusBadge status={p.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>

      {creating && (
        <Modal title="New patient" onClose={() => setCreating(false)}>
          <PatientForm
            onCancel={() => setCreating(false)}
            onCreated={(patient) => {
              setCreating(false);
              navigate(`/patients/${patient.id}`);
            }}
          />
        </Modal>
      )}
    </>
  );
}
