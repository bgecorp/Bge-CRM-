import { useState } from 'react';
import { api } from '../api.js';
import { Panel, useApi } from '../components.jsx';

const MAX = 10;
const HOURS = Array.from({ length: 24 }, (_, h) => h);

function hourLabel(h) {
  return h === 0 ? '12 midnight' : h === 12 ? '12 noon' : h < 12 ? `${h} am` : `${h - 12} pm`;
}

function span(minutes) {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return [h ? `${h} h` : '', m ? `${m} min` : ''].filter(Boolean).join(' ') || '0 min';
}

function parse(text) {
  return String(text || '').split(',').map((v) => parseInt(v, 10)).filter((n) => n > 0);
}

/** Settings > Follow-up messages: the bot writes again to a customer who has not filled in the form. */
export default function FollowUpsPanel() {
  const { data, reload } = useApi(() => api.get('/settings'), []);
  const [form, setForm] = useState(null);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  if (!data) return null;
  const values = form ?? {
    on: !!data.messenger_follow_ups,
    steps: parse(data.messenger_follow_up_minutes).map(String),
    from: data.messenger_follow_up_quiet_from,
    to: data.messenger_follow_up_quiet_to,
  };
  const change = (patch) => {
    setSaved(false);
    setError('');
    setForm({ ...values, ...patch });
  };
  const setStep = (i, v) => change({ steps: values.steps.map((s, j) => (j === i ? v : s)) });

  const minutes = values.steps.map((s) => parseInt(s, 10));
  const valid = minutes.length > 0 && minutes.every((n) => Number.isInteger(n) && n >= 1 && n <= 1440);
  let total = 0;
  const times = valid ? minutes.map((n) => span((total += n))) : [];

  async function submit(e) {
    e.preventDefault();
    if (!valid) {
      setError('Each waiting time must be a number from 1 to 1440 minutes (1440 minutes = 24 hours).');
      return;
    }
    setBusy(true);
    try {
      await api.put('/settings', {
        messenger_follow_ups: values.on,
        messenger_follow_up_minutes: minutes.join(', '),
        messenger_follow_up_quiet_from: Number(values.from),
        messenger_follow_up_quiet_to: Number(values.to),
      });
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
    <Panel title="Follow-up messages">
      <form onSubmit={submit} className="follow-ups">
        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={values.on} onChange={(e) => change({ on: e.target.checked })} /> Message again a customer who has not filled in the form</span>
          <span className="field-hint">
            When a customer goes quiet, the bot writes to them again, each time with a new angle. It stops only when they fill in the form or say they are not interested; a reply from your team or a “Needs a person” mark does not stop it. When the customer writes back, the bot answers and the follow-ups start over.
          </span>
        </label>

        <div className="follow-ups-steps">
          {values.steps.map((s, i) => (
            <div key={i} className="follow-ups-step">
              <span>Follow-up {i + 1}:</span>
              <input type="number" min="1" max="1440" value={s} onChange={(e) => setStep(i, e.target.value)} aria-label={`Minutes before follow-up ${i + 1}`} />
              <span>minutes after {i === 0 ? 'the bot’s last reply' : `follow-up ${i}`}</span>
              {values.steps.length > 1 && <button type="button" className="btn btn-ghost btn-small" onClick={() => change({ steps: values.steps.filter((_, j) => j !== i) })}>Remove</button>}
            </div>
          ))}
          {values.steps.length < MAX && <div><button type="button" className="btn btn-ghost btn-small" onClick={() => change({ steps: [...values.steps, '60'] })}>+ Add a follow-up</button></div>}
        </div>
        {valid && (
          <p className="muted small">
            With these times, a quiet customer gets up to {times.length} follow-up{times.length === 1 ? '' : 's'}: {times.join(', ')} after the bot’s last reply.
          </p>
        )}

        <div className="follow-ups-step">
          <span>No follow-ups from</span>
          <select value={values.from} onChange={(e) => change({ from: Number(e.target.value) })} aria-label="Quiet hours start">
            {HOURS.map((h) => <option key={h} value={h}>{hourLabel(h)}</option>)}
          </select>
          <span>to</span>
          <select value={values.to} onChange={(e) => change({ to: Number(e.target.value) })} aria-label="Quiet hours end">
            {HOURS.map((h) => <option key={h} value={h}>{hourLabel(h)}</option>)}
          </select>
          <span className="muted small">{Number(values.from) === Number(values.to) ? 'Same hour twice: follow-ups can go out at any hour.' : 'A follow-up due in these hours waits until they end.'}</span>
        </div>

        <p className="muted small">
          Messenger lets a Page message a customer only within 24 hours of the customer’s last message, so no follow-up is sent after that. The AI writes each follow-up, so each one costs about the same as one normal reply.
        </p>

        <div className="form-actions">
          {error && <span className="field-error">{error}</span>}
          {saved && <span className="muted">Saved. {data.messenger_follow_ups ? 'Follow-ups are on.' : 'Follow-ups are off.'}</span>}
          <button className="btn btn-primary" disabled={!form || busy}>Save follow-ups</button>
        </div>
      </form>
    </Panel>
  );
}
