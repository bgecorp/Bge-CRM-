import { Fragment, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, qs } from '../api.js';
import { Badge, Empty, Field, Loading, Modal, PageHeader, Panel, useApi } from '../components.jsx';
import { FOLLOW_UP_TYPE_LABELS, NEXT_ACTION_LABELS, OUTCOME_LABELS, date, dueLabel, today } from '../format.js';
import OutcomeForm from './OutcomeForm.jsx';

const TABS = [
  { key: 'overdue', label: 'Overdue' },
  { key: 'today', label: 'Due today' },
  { key: 'upcoming', label: 'Upcoming' },
  { key: 'completed', label: 'Completed' },
];

export default function FollowUps() {
  const [bucket, setBucket] = useState('today');
  const [repId, setRepId] = useState('');
  const [completing, setCompleting] = useState(null);
  const [creating, setCreating] = useState(false);
  const [pasting, setPasting] = useState(null);
  const [copied, setCopied] = useState(null);

  // The ready check-in message goes on the clipboard: the chat box in Business Suite or ManyChat cannot be filled in from here.
  function copy(text, id) {
    const done = () => setCopied(id);
    // Older browsers, and pages the browser will not let use the clipboard directly.
    const oldWay = () => {
      const box = document.createElement('textarea');
      box.value = text;
      box.style.position = 'fixed';
      box.style.opacity = '0';
      document.body.appendChild(box);
      box.select();
      const ok = document.execCommand('copy');
      box.remove();
      setCopied(ok ? id : null);
    };
    if (navigator.clipboard?.writeText) navigator.clipboard.writeText(text).then(done, oldWay);
    else oldWay();
  }

  const params = qs({ bucket, sales_rep_id: repId });
  const { data, error, loading, reload } = useApi(() => api.get('/follow-ups' + params), [params]);
  const { data: reps } = useApi(() => api.get('/sales-reps'), []);

  return (
    <>
      <PageHeader title="Follow-ups" subtitle="Your reminders. One is added automatically a few days after a customer’s first order, and one some days after an approved free-trial form, to ask how the free packs are selling (the days are in Settings).">
        <button className="btn btn-primary" onClick={() => setCreating(true)}>New follow-up</button>
      </PageHeader>

      <div className="toolbar">
        <div className="tabs">
          {TABS.map((t) => (
            <button key={t.key} className={bucket === t.key ? 'tab active' : 'tab'} onClick={() => setBucket(t.key)}>
              {t.label}
              {data?.counts?.[t.key] !== undefined && <span className="tab-count">{data.counts[t.key]}</span>}
            </button>
          ))}
        </div>
        <select value={repId} onChange={(e) => setRepId(e.target.value)}>
          <option value="">All representatives</option>
          {(reps || []).map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
        </select>
      </div>

      <Panel flush>
        <Loading error={error} loading={loading && !data} />
        {data && data.items.length === 0 && <Empty>Nothing here.</Empty>}
        {data && data.items.length > 0 && (
          <table className="table">
            <thead>
              <tr>
                <th>{bucket === 'completed' ? 'Completed' : 'Follow-Up Date'}</th>
                <th>Store</th>
                <th>Phone</th>
                <th>Representative</th>
                <th>Type</th>
                <th>Follow-up reason</th>
                <th>{bucket === 'completed' ? 'Customer response' : 'Next action'}</th>
                {bucket !== 'completed' && <th />}
              </tr>
            </thead>
            <tbody>
              {data.items.map((f) => {
                const checkIn = f.type === 'trial_check_in' && bucket !== 'completed';
                // A reply typed in ManyChat's Live Chat pauses the bot for that customer; one typed in Business Suite
                // does not. So a check-in opens the Business Suite inbox, and ManyChat is the backup.
                const viaInbox = checkIn && data.inbox_url && f.messenger_reply_until;
                const chatUrl = viaInbox ? data.inbox_url : f.store.messenger_url;
                const chatTitle = viaInbox
                  ? `Open the Business Suite inbox${f.messenger_name ? `, then search for “${f.messenger_name}”` : ''}`
                  : f.store.messenger_url?.includes('manychat.com') ? 'Open this customer’s chat in ManyChat' : 'Open this customer’s chat';
                return (
                <Fragment key={f.id}>
                <tr className={checkIn ? 'has-detail' : undefined}>
                  <td>
                    {bucket === 'completed' ? date(f.completed_at) : f.due_date ? date(f.due_date) : null}
                    {bucket !== 'completed' && f.due_date && <div className={`small ${f.days_until_due < 0 ? 'text-danger' : 'muted'}`}>{dueLabel(f.days_until_due)}</div>}
                    {bucket !== 'completed' && <FollowUpStatus days={f.days_until_due} />}
                  </td>
                  <td className="keep">
                    {f.store.messenger_url ? (
                      <a href={chatUrl} target="_blank" rel="noopener noreferrer" onClick={() => { if (f.ready_message && bucket !== 'completed') copy(f.ready_message, f.id); }} title={chatTitle}>
                        {f.store.name} <span className="fb-mark">Chat</span>
                      </a>
                    ) : f.store.facebook_url ? (
                      <a href={f.store.facebook_url} target="_blank" rel="noopener noreferrer" title="Open Facebook page">
                        {f.store.name} <span className="fb-mark" aria-label="Facebook">f</span>
                      </a>
                    ) : (
                      <Link to={`/stores/${f.store.id}`}>{f.store.name}</Link>
                    )}
                    <div className="muted small">
                      {f.store.contact_person}
                      {(f.store.messenger_url || f.store.facebook_url) && (
                        <> {f.store.contact_person && '· '}<Link to={`/stores/${f.store.id}`}>Store details</Link></>
                      )}
                    </div>
                  </td>
                  <td>{f.store.phone || '-'}</td>
                  <td>{f.sales_rep?.name || <span className="muted">Unassigned</span>}</td>
                  <td><Badge>{FOLLOW_UP_TYPE_LABELS[f.type]}</Badge></td>
                  <td>{f.reason}</td>
                  <td>
                    {bucket === 'completed'
                      ? (
                        <>
                          {OUTCOME_LABELS[f.outcome] || f.status}
                          <div className="muted small">
                            {NEXT_ACTION_LABELS[f.next_action] || f.next_action}
                            {f.next_order_date && <> · next order {date(f.next_order_date)}</>}
                          </div>
                        </>
                      )
                      : NEXT_ACTION_LABELS[f.next_action] || f.next_action || '-'}
                  </td>
                  {bucket !== 'completed' && (
                    <td className="right"><button className="btn btn-small" onClick={() => setCompleting(f)}>Record response</button></td>
                  )}
                </tr>
                {checkIn && (
                  <tr className="detail-row">
                    <td colSpan="8">
                      <MessengerWindow until={f.messenger_reply_until} name={f.messenger_name} inboxUrl={data.inbox_url} manyChatUrl={f.store.messenger_url?.includes('manychat.com') ? f.store.messenger_url : null} staffAt={f.messenger_staff_at} onPaste={() => setPasting(f)} message={f.ready_message} copied={copied === f.id} onCopy={() => copy(f.ready_message, f.id)} />
                    </td>
                  </tr>
                )}
                </Fragment>
                );
              })}
            </tbody>
          </table>
        )}
      </Panel>

      {completing && (
        <OutcomeForm followUp={completing} onClose={() => setCompleting(null)} onSaved={() => { setCompleting(null); reload(); }} />
      )}
      {pasting && <PasteSentMessage followUp={pasting} onClose={() => setPasting(null)} onSaved={() => { setPasting(null); reload(); }} />}
      {creating && <NewFollowUp onClose={() => setCreating(false)} onSaved={() => { setCreating(false); reload(); }} />}
    </>
  );
}

export function NewFollowUp({ onClose, onSaved }) {
  const { data: stores } = useApi(() => api.get('/stores?sort=name'), []);
  const [form, setForm] = useState({ store_id: '', due_date: today(), reason: '', next_action: '' });
  const [errors, setErrors] = useState({});
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });

  async function submit(e) {
    e.preventDefault();
    try {
      await api.post('/follow-ups', form);
      onSaved();
    } catch (err) {
      setErrors(err.errors || { store_id: err.message });
    }
  }

  return (
    <Modal title="New follow-up" onClose={onClose}>
      <form onSubmit={submit} className="form-grid">
        <Field label="Store" error={errors.store_id}>
          <select value={form.store_id} onChange={set('store_id')} required>
            <option value="">Select store</option>
            {(stores || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </Field>
        <Field label="Due date" error={errors.due_date}>
          <input type="date" value={form.due_date} onChange={set('due_date')} required />
        </Field>
        <Field label="Reason" error={errors.reason}>
          <input value={form.reason} onChange={set('reason')} placeholder="e.g. Introduce new product" />
        </Field>
        <Field label="Next action" error={errors.next_action}>
          <select value={form.next_action} onChange={set('next_action')}>
            <option value="">None</option>
            {Object.entries(NEXT_ACTION_LABELS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </Field>
        <div className="form-actions span-2">
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button type="submit" className="btn btn-primary">Create</button>
        </div>
      </form>
    </Modal>
  );
}

function FollowUpStatus({ days }) {
  if (days === null || days === undefined) return null;
  const [tone, label] = days < 0 ? ['danger', 'Overdue'] : days === 0 ? ['danger', 'Due Today'] : days <= 3 ? ['warning', 'Due Soon'] : ['ok', 'Upcoming'];
  return <div><span className={`tag tag-${tone}`}>{label}</span></div>;
}

/** A free-trial check-in is sent by a person in Messenger, which allows it for 7 days after the customer's last message. */
function MessengerWindow({ until, name, inboxUrl, manyChatUrl, staffAt, onPaste, message, copied, onCopy }) {
  if (!until) return <div className="muted small">No Messenger chat is linked to this customer: text or call them.</div>;
  // Two doors, both open to a person for the same 7 days. Business Suite comes first: a reply there leaves the bot
  // on, so it answers when the customer writes back. It cannot be opened on one customer by a link, so it opens on
  // the inbox and the name is searched there. ManyChat opens right on the customer, but a reply typed there pauses
  // its automations for that customer (30 minutes by default), and with them the bot.
  const at = new Date(until);
  const time = (d) => d.toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  const when = time(at);
  const open = at > new Date();
  const search = name ? <>, then search for “{name}”</> : null;
  const how = inboxUrl
    ? <> Tap “Chat” beside the store name to open the Business Suite inbox{search}. The bot stays on when you reply there.</>
    : <> Tap “Chat” beside the store name to message them in ManyChat.</>;
  const pauseNote = <>Replying in ManyChat switches the bot off for this customer (30 minutes, set in ManyChat). To switch it back on sooner, tap the pause icon at the top of that chat, then “Resume automations”.</>;
  return (
    <>
      {open
        ? <div className="muted small">Messenger: a person can still message them until {when}.{how}</div>
        : <div className="field-error small">Messenger closed on {when} (7 days after their last message). Text or call them; the chat opens again when they message the Page.</div>}
      {message && (
        <div className="ready-message">
          <div className="muted small">Ready message. Tapping “Chat” copies it too: paste it in the chat, change it if you like, and send.</div>
          <div className="ready-message-text">{message}</div>
        </div>
      )}
      <div className="sent-elsewhere">
        {open && inboxUrl && <a className="btn btn-small btn-primary" href={inboxUrl} target="_blank" rel="noopener noreferrer" onClick={() => { if (message) onCopy(); }}>Open Business Suite</a>}
        {message && <button type="button" className="btn btn-small" onClick={onCopy}>{copied ? 'Copied ✓' : 'Copy message'}</button>}
        <button type="button" className="btn btn-small" onClick={onPaste}>Paste what you sent</button>
        {staffAt && <span className="muted small">Last message from your team saved here: {time(new Date(staffAt))}</span>}
      </div>
      {open && inboxUrl && manyChatUrl && (
        <div className="muted small backup-door">
          Backup: <a href={manyChatUrl} target="_blank" rel="noopener noreferrer" onClick={() => { if (message) onCopy(); }}>open this chat in ManyChat</a>. {pauseNote}
        </div>
      )}
      {open && !inboxUrl && <div className="muted small backup-door">{pauseNote}</div>}
    </>
  );
}

/** This site cannot see a message sent in Business Suite or ManyChat: the team pastes it in, and it is saved in the chat here. */
function PasteSentMessage({ followUp, onClose, onSaved }) {
  // Starts with the ready message, which is usually what was sent.
  const [text, setText] = useState(followUp.ready_message || '');
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  async function submit(e) {
    e.preventDefault();
    setSaving(true);
    try {
      await api.post(`/follow-ups/${followUp.id}/sent-message`, { text });
      onSaved();
    } catch (err) {
      setError(err.errors?.text?.[0] || err.message);
      setSaving(false);
    }
  }

  return (
    <Modal title={`Paste what you sent to ${followUp.store.name}`} onClose={onClose}>
      <form onSubmit={submit} className="form-grid">
        <div className="span-2 muted small">
          This website cannot see a message you sent in Business Suite or ManyChat. Put it here after sending: the ready message is already filled in, change it if you sent something else.
          <strong> Nothing is sent to the customer from this box.</strong> It is only saved in their chat on this website,
          so the history is complete and the bot knows what you said when the customer answers.
        </div>
        <div className="span-2">
          <Field label="The message you sent" error={error}>
            <textarea rows="6" maxLength="2000" value={text} onChange={(e) => setText(e.target.value)} placeholder="Paste the message here" required autoFocus />
          </Field>
        </div>
        <div className="form-actions span-2">
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button type="submit" className="btn btn-primary" disabled={saving || !text.trim()}>{saving ? 'Saving…' : 'Save in the chat'}</button>
        </div>
      </form>
    </Modal>
  );
}
