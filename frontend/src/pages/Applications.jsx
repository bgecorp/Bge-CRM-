import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { API_BASE, api, qs } from '../api.js';
import { getToken } from '../auth.js';
import { ConfirmDelete, Empty, Field, Loading, Modal, PageHeader, Panel, useApi } from '../components.jsx';
import { CATEGORY_LABELS } from '../format.js';
import { CheckResult, Thumb, prepare } from './PhotoCheckPanel.jsx';

const STATUS = {
  new: { label: 'New', tone: 'danger' },
  approved: { label: 'Approved', tone: 'ok' },
  rejected: { label: 'Rejected', tone: 'neutral' },
};
const SOURCE = { manual: 'Typed in by staff', messenger: 'Messenger' };
// What happened to the "you are approved" message after an automatic approval.
const TOLD = {
  waiting: 'The bot is about to tell the customer',
  sent: 'Customer told in Messenger',
  failed: 'Customer NOT told: the message could not be sent',
  skipped: 'Customer NOT told: message them yourself',
};
const MAX_PHOTOS = 4;

function when(value) {
  return new Date(value).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/** Free-trial applications: each one waits here until a person approves or rejects it. */
export default function Applications() {
  const [status, setStatus] = useState('new');
  const params = qs({ status });
  const { data, error, loading, reload } = useApi(() => api.get('/applications' + params), [params]);
  const [openId, setOpenId] = useState(null);
  const [adding, setAdding] = useState(false);
  const counts = data?.counts || {};
  const all = Object.values(counts).reduce((a, b) => a + Number(b), 0);

  return (
    <>
      <PageHeader title="Applications" subtitle="Stores applying for the free trial. Claude checks the photos; you decide, unless automatic approval is on in Settings.">
        <button className="btn btn-primary" onClick={() => setAdding(true)}>Add application</button>
      </PageHeader>

      <div className="toolbar">
        <div className="tabs">
          {Object.entries(STATUS).map(([key, s]) => (
            <button key={key} className={status === key ? 'tab active' : 'tab'} onClick={() => setStatus(key)}>
              {s.label} <span className="tab-count">{counts[key] || 0}</span>
            </button>
          ))}
          <button className={status === '' ? 'tab active' : 'tab'} onClick={() => setStatus('')}>All <span className="tab-count">{all}</span></button>
        </div>
      </div>

      <Panel flush>
        <p className="notice">Approving adds the store to Customers as a prospect with the store type you choose. Nothing is sent to the applicant from here yet.</p>
        <Loading error={error} loading={loading && !data} />
        {data && data.applications.length === 0 && <Empty>No applications here yet.</Empty>}
        {data && data.applications.length > 0 && (
          <table className="table">
            <thead>
              <tr><th>Store</th><th>Contact</th><th>Claude’s check</th><th>Status</th><th aria-label="Actions" /></tr>
            </thead>
            <tbody>
              {data.applications.map((a) => (
                <tr key={a.id} className="clickable" onClick={() => setOpenId(a.id)}>
                  <td>
                    <strong>{a.store_name}</strong>
                    <div className="muted small">{when(a.created_at)} · {SOURCE[a.source] || a.source}</div>
                  </td>
                  <td>
                    {a.owner_name || '-'}
                    <div className="muted small">{a.phone || ''}</div>
                    <div className="muted small">{a.address || ''}</div>
                  </td>
                  <td><CheckSummary a={a} /></td>
                  <td className="keep">
                    <span className={`tag tag-${STATUS[a.status]?.tone}`}>{STATUS[a.status]?.label}</span>
                    {a.category && <div className="muted small">{CATEGORY_LABELS[a.category]}</div>}
                    {a.auto_approved ? <div className="muted small">by the AI check</div> : a.reviewer && <div className="muted small">by {a.reviewer.name}</div>}
                    {a.status === 'new' && a.check?.auto_hold && <div className="muted small">Waits for you: {a.check.auto_hold}</div>}
                    {TOLD[a.approved_message] && <div className="muted small">{TOLD[a.approved_message]}</div>}
                  </td>
                  <td className="right"><button className="btn btn-small" onClick={(e) => { e.stopPropagation(); setOpenId(a.id); }}>{a.status === 'new' ? 'Review' : 'Open'}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Panel>

      {adding && <AddForm onClose={() => setAdding(false)} onSaved={(a) => { setAdding(false); reload(); setOpenId(a.id); }} />}
      {openId && <Review id={openId} onClose={() => setOpenId(null)} onChanged={reload} />}
    </>
  );
}

function CheckSummary({ a }) {
  if (a.check) {
    return (
      <>
        {a.check.store_type_label}
        <div className="small">
          {a.check.needs_review ? <span className="tag tag-warning">Look at this one</span> : <span className="tag tag-ok">No problems found</span>}
        </div>
      </>
    );
  }
  return <span className="muted">{a.check_error ? 'Check failed' : 'Not checked yet'}</span>;
}

/** A private picture: fetched with the sign-in token, because image tags cannot send one. */
function PrivateImage({ applicationId, fileId, alt }) {
  const [url, setUrl] = useState(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let objectUrl;
    let cancelled = false;
    fetch(`${API_BASE}/applications/${applicationId}/files/${fileId}`, { headers: { Authorization: `Bearer ${getToken()}` } })
      .then((res) => (res.ok ? res.blob() : Promise.reject(new Error('failed'))))
      .then((blob) => {
        if (cancelled) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      })
      .catch(() => { if (!cancelled) setFailed(true); });
    return () => {
      cancelled = true;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [applicationId, fileId]);

  if (failed) return <div className="app-photo app-photo-missing">Picture could not be loaded</div>;
  if (!url) return <div className="app-photo app-photo-missing">Loading…</div>;
  return <a className="app-photo" href={url} target="_blank" rel="noreferrer" title="Open full size"><img src={url} alt={alt} /></a>;
}

function Review({ id, onClose, onChanged }) {
  const { data: a, error, reload } = useApi(() => api.get(`/applications/${id}`), [id]);
  const [category, setCategory] = useState('');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState('');
  const [message, setMessage] = useState('');
  const [deleting, setDeleting] = useState(false);

  // Start from Claude's suggestion; the person can change it.
  useEffect(() => {
    if (!a) return;
    setCategory(a.category || (CATEGORY_LABELS[a.check?.store_type] ? a.check.store_type : ''));
    setNotes(a.review_notes || '');
  }, [a]);

  async function run(label, action) {
    setBusy(label);
    setMessage('');
    try {
      await action();
      await reload();
      onChanged();
    } catch (err) {
      setMessage(err.errors?.category?.[0] || err.message);
    } finally {
      setBusy('');
    }
  }

  const check = () => run('check', () => api.post(`/applications/${id}/check`));
  const decide = (decision) => run(decision, () => api.post(`/applications/${id}/decide`, { decision, category: category || null, review_notes: notes || null }));

  if (error) return <Modal title="Application" onClose={onClose}><div className="alert alert-error">{error.message}</div></Modal>;
  if (!a) return <Modal title="Application" onClose={onClose}><p className="muted">Loading…</p></Modal>;

  const photos = a.files.filter((f) => f.kind === 'store_photo');
  const permit = a.files.find((f) => f.kind === 'permit');
  const decided = a.status !== 'new';

  return (
    <Modal title={`${a.store_name}`} onClose={onClose} wide>
      <div className="app-review">
        <div>
          <div className="field-label">Store photos</div>
          <div className="app-photos">
            {photos.map((f, i) => <PrivateImage key={f.id} applicationId={a.id} fileId={f.id} alt={`Store photo ${i + 1}`} />)}
            {photos.length === 0 && <p className="muted">No store photos.</p>}
          </div>
          <div className="field-label">Business permit</div>
          <div className="app-photos">
            {permit ? <PrivateImage applicationId={a.id} fileId={permit.id} alt="Business permit" /> : <p className="muted">No permit was sent.</p>}
          </div>
        </div>

        <div>
          <dl className="bot-result-list app-details">
            <dt>Status</dt><dd><span className={`tag tag-${STATUS[a.status]?.tone}`}>{STATUS[a.status]?.label}</span>{a.auto_approved ? <span className="muted small"> by the AI check, {when(a.reviewed_at)}</span> : a.reviewer && <span className="muted small"> by {a.reviewer.name}, {when(a.reviewed_at)}</span>}</dd>
            {a.status === 'new' && a.check?.auto_hold && (<><dt>Not approved by itself</dt><dd>{a.check.auto_hold}</dd></>)}
            {TOLD[a.approved_message] && (<><dt>Approved message</dt><dd>{TOLD[a.approved_message]}</dd></>)}
            <dt>Owner</dt><dd>{a.owner_name || '-'}</dd>
            <dt>Mobile</dt><dd>{a.phone || '-'}</dd>
            <dt>Address</dt><dd>{a.address || '-'}</dd>
            {a.stated_category && (<><dt>Type the customer picked</dt><dd>{CATEGORY_LABELS[a.stated_category] || a.stated_category}</dd></>)}
            <dt>Received</dt><dd>{when(a.created_at)} · {SOURCE[a.source] || a.source}</dd>
            {a.messenger_url && (<><dt>Chat</dt><dd><a href={a.messenger_url} target="_blank" rel="noreferrer">Open chat</a></dd></>)}
            {a.notes && (<><dt>Notes</dt><dd>{a.notes}</dd></>)}
            {a.store && (<><dt>Customer record</dt><dd><Link to={`/stores/${a.store.id}`}>{a.store.name}</Link></dd></>)}
          </dl>

          <div className="app-check-head">
            <strong>Claude’s check</strong>
            <button className="btn btn-small" onClick={check} disabled={busy !== '' || photos.length === 0}>
              {busy === 'check' ? 'Checking… up to a minute' : a.check ? 'Check again' : 'Run check'}
            </button>
          </div>
          {a.check_error && <div className="alert alert-error app-gap">{a.check_error}</div>}
          {a.check ? <CheckResult r={a.check} /> : !a.check_error && <p className="muted">Not checked yet. Run the check to get Claude’s suggested store type.</p>}

          <div className="app-decide">
            <Field label="Store type" hint={a.check && CATEGORY_LABELS[a.check.store_type] ? 'Starts with Claude’s suggestion. Change it if you disagree.' : 'Choose the store type yourself.'}>
              <select value={category} onChange={(e) => setCategory(e.target.value)} disabled={decided}>
                <option value="">Choose…</option>
                {Object.entries(CATEGORY_LABELS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </select>
            </Field>
            <Field label="Your notes (optional)">
              <input value={notes} onChange={(e) => setNotes(e.target.value)} disabled={a.status === 'approved'} placeholder="e.g. Called the owner, confirmed address" />
            </Field>
          </div>
          {message && <div className="alert alert-error app-gap">{message}</div>}
          <div className="form-actions">
            <button className="btn btn-ghost" onClick={() => setDeleting(true)} disabled={busy !== ''}>Delete</button>
            {a.status !== 'approved' && <button className="btn" onClick={() => decide('reject')} disabled={busy !== '' || a.status === 'rejected'}>{busy === 'reject' ? 'Saving…' : 'Reject'}</button>}
            {a.status !== 'approved' && <button className="btn btn-primary" onClick={() => decide('approve')} disabled={busy !== '' || !category}>{busy === 'approve' ? 'Saving…' : 'Approve and add to Customers'}</button>}
          </div>
        </div>
      </div>

      {deleting && (
        <ConfirmDelete
          title="Delete application"
          message={`Delete the application from ${a.store_name} and its pictures? ${a.store ? 'The customer record stays.' : 'Use this for spam or tests; reject real ones instead.'}`}
          onClose={() => setDeleting(false)}
          onConfirm={async () => { await api.del(`/applications/${a.id}`); onChanged(); onClose(); }}
        />
      )}
    </Modal>
  );
}

function AddForm({ onClose, onSaved }) {
  const [form, setForm] = useState({ store_name: '', owner_name: '', phone: '', address: '', messenger_url: '', notes: '' });
  const [photos, setPhotos] = useState([]);
  const [permit, setPermit] = useState(null);
  const [errors, setErrors] = useState({});
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });

  async function addPhotos(e) {
    const files = [...e.target.files];
    e.target.value = '';
    setMessage('');
    try {
      const added = await Promise.all(files.map(prepare));
      setPhotos([...photos, ...added].slice(0, MAX_PHOTOS));
    } catch (err) {
      setMessage(err.message);
    }
  }

  async function addPermit(e) {
    const file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    setMessage('');
    try {
      setPermit(await prepare(file));
    } catch (err) {
      setMessage(err.message);
    }
  }

  async function submit(e) {
    e.preventDefault();
    if (photos.length === 0) {
      setMessage('Add at least one store photo.');
      return;
    }
    setBusy(true);
    setMessage('');
    const strip = ({ media_type, data }) => ({ media_type, data });
    const text = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v.trim() || null]));
    try {
      const saved = await api.post('/applications', { ...text, store_photos: photos.map(strip), permit: permit ? strip(permit) : null });
      // The check can take a while; a failure is shown on the review screen, where it can be run again.
      await api.post(`/applications/${saved.id}/check`).catch(() => {});
      onSaved(saved);
    } catch (err) {
      setErrors(err.errors || {});
      setMessage(err.message);
      setBusy(false);
    }
  }

  return (
    <Modal title="Add application" onClose={onClose}>
      <form onSubmit={submit} className="form-grid">
        <Field label="Store name" error={errors.store_name}><input value={form.store_name} onChange={set('store_name')} required /></Field>
        <Field label="Owner’s name" error={errors.owner_name}><input value={form.owner_name} onChange={set('owner_name')} /></Field>
        <Field label="Mobile number" error={errors.phone}><input value={form.phone} onChange={set('phone')} /></Field>
        <Field label="Messenger chat link (optional)" error={errors.messenger_url}><input type="url" value={form.messenger_url} onChange={set('messenger_url')} placeholder="https://…" /></Field>
        <div className="span-2"><Field label="Complete address" error={errors.address}><input value={form.address} onChange={set('address')} /></Field></div>
        <div className="span-2">
          <div className="field-label">Store photos (up to {MAX_PHOTOS})</div>
          <div className="bot-thumbs">
            {photos.map((p, i) => <Thumb key={i} file={p} onRemove={() => setPhotos(photos.filter((_, j) => j !== i))} />)}
            {photos.length < MAX_PHOTOS && (
              <label className="bot-add"><input type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={addPhotos} hidden />+ Add photo</label>
            )}
          </div>
        </div>
        <div className="span-2">
          <div className="field-label">Business permit (optional)</div>
          <div className="bot-thumbs">
            {permit ? <Thumb file={permit} onRemove={() => setPermit(null)} /> : (
              <label className="bot-add"><input type="file" accept="image/jpeg,image/png,image/webp" onChange={addPermit} hidden />+ Add permit</label>
            )}
          </div>
        </div>
        <div className="span-2"><Field label="Notes (optional)" error={errors.notes}><input value={form.notes} onChange={set('notes')} /></Field></div>
        {message && <div className="alert alert-error span-2">{message}</div>}
        <div className="form-actions span-2">
          {busy && <span className="muted">Saving and checking the photos… up to a minute.</span>}
          <button type="button" className="btn" onClick={onClose} disabled={busy}>Cancel</button>
          <button type="submit" className="btn btn-primary" disabled={busy}>Save and check photos</button>
        </div>
      </form>
    </Modal>
  );
}
