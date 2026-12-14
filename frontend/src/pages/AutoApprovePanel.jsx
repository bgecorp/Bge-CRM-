import { useState } from 'react';
import { api } from '../api.js';
import { Panel, useApi } from '../components.jsx';

/** The owner's switch that lets the AI check approve the applications it finds nothing wrong with. */
export default function AutoApprovePanel() {
  const { data, reload } = useApi(() => api.get('/settings'), []);
  const [form, setForm] = useState(null);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  if (!data) return null;
  const values = form ?? { on: !!data.applications_auto_approve, limit: String(data.applications_auto_approve_daily_limit) };
  const change = (patch) => {
    setSaved(false);
    setError('');
    setForm({ ...values, ...patch });
  };
  const limit = parseInt(values.limit, 10);
  const valid = Number.isInteger(limit) && limit >= 1 && limit <= 500;

  async function submit(e) {
    e.preventDefault();
    if (!valid) {
      setError('The daily limit must be a number from 1 to 500.');
      return;
    }
    setBusy(true);
    try {
      await api.put('/settings', { applications_auto_approve: values.on, applications_auto_approve_daily_limit: limit });
      setForm(null);
      setSaved(true);
      reload();
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Panel title="Automatic approval">
      <form onSubmit={submit} className="follow-ups">
        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={values.on} onChange={(e) => change({ on: e.target.checked })} /> Let the AI check approve clean applications</span>
          <span className="field-hint">
            An application from Messenger is approved by itself when the AI check is highly sure of the store type, a business permit was sent and can be read,
            and the check has no concern about the photos or the permit. Every other application waits in Applications for a person, as before.
            An approved chat is marked “Needs a person”, so your team knows to message the customer and send the free packs.
          </span>
        </label>

        <div className="follow-ups-step">
          <span>Approve at most</span>
          <input type="number" min="1" max="500" value={values.limit} onChange={(e) => change({ limit: e.target.value })} aria-label="Automatic approvals a day" />
          <span>applications a day by itself. The rest wait for a person.</span>
        </div>

        <p className="muted small">
          It also waits for a person when the mobile number is already on a customer, or on an application your team approved or rejected before.
          Test chats are never approved this way. It adds no AI cost: it uses the check every application already gets.
        </p>

        <div className="form-actions">
          {error && <span className="field-error">{error}</span>}
          {saved && <span className="muted">Saved. {data.applications_auto_approve ? 'Automatic approval is on.' : 'Automatic approval is off.'}</span>}
          <button className="btn btn-primary" disabled={!form || busy}>Save</button>
        </div>
      </form>
    </Panel>
  );
}
