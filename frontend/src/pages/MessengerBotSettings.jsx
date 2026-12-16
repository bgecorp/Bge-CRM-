import { useEffect, useRef, useState } from 'react';
import { api } from '../api.js';
import { Badge, Panel, useApi } from '../components.jsx';
import BotPicturesPanel from './BotPicturesPanel.jsx';
import AutoApprovePanel from './AutoApprovePanel.jsx';
import ChatOrdersPanel from './ChatOrdersPanel.jsx';
import FollowUpsPanel from './FollowUpsPanel.jsx';
import PhotoCheckPanel from './PhotoCheckPanel.jsx';

// Short help under each field. Titles come from the server (backend/config/messenger_bot.php).
const HINTS = {
  tone: 'How the bot talks: language, politeness, how long the replies are.',
  offer: 'What stores get and what it costs. The bot quotes only what is written here.',
  faqs: 'Questions customers often ask, each with the answer to give.',
  collect: 'The details and photos the bot asks for before an application is complete.',
  store_types: 'How to tell the four store types apart from the photos.',
  kits: 'What each store type receives (tarp size, materials).',
  handover: 'The bot answers all the time. This is what it says when a customer asks to talk to a person.',
  never_say: 'Things the bot must never say or promise.',
};

const PENDING = /\[(FILL IN|CONFIRM)[^\]]*\]/g;

export default function MessengerBotSettings() {
  const { data, reload } = useApi(() => api.get('/messenger-bot'), []);
  const [form, setForm] = useState(null);
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);

  if (!data) return null;
  const values = form ?? data.instructions;
  const dirty = form !== null;
  const shortKeys = Object.keys(data.sections).filter((k) => k !== 'detailed');
  const pending = Object.values(values).join('\n').match(PENDING)?.length ?? 0;

  const set = (k) => (e) => {
    setNotice('');
    setForm({ ...values, [k]: e.target.value });
  };

  async function save() {
    setSaving(true);
    try {
      await api.put('/messenger-bot', values);
      setErrors({});
      setForm(null);
      setNotice('Saved. The bot uses these instructions now.');
      reload();
    } catch (err) {
      setErrors(err.errors || {});
      setNotice(err.message);
    } finally {
      setSaving(false);
    }
  }

  async function restore(version) {
    const when = new Date(version.saved_at).toLocaleString();
    if (dirty && !window.confirm('You have unsaved changes. Restoring will discard them. Continue?')) return;
    if (!window.confirm(`Restore the version saved ${when}? It becomes the instructions in use, and the current one stays in the history.`)) return;
    await api.post(`/messenger-bot/versions/${version.id}/restore`);
    setForm(null);
    setErrors({});
    setNotice(`Restored the version saved ${when}.`);
    reload();
  }

  return (
    <>
      <Panel
        title="Messenger Bot instructions"
        actions={dirty ? <Badge tone="warning">Unsaved changes</Badge> : data.is_draft ? <Badge tone="warning">First draft, not saved yet</Badge> : <Badge tone="ok">In use</Badge>}
      >
        <p className="muted bot-intro">
          What Claude follows when it answers store owners on Messenger. Fill in the short fields, and put anything longer or more
          detailed (step-by-step flows, special cases, examples) in <strong>Detailed instructions</strong> at the bottom.
          Some safety rules are built in and can’t be changed here: the bot never approves applications, changes prices,
          or asks for passwords or bank details. About health benefits it says only what you write here.
        </p>
        {pending > 0 && (
          <div className="bot-pending">
            {pending} {pending === 1 ? 'place still needs' : 'places still need'} your answer: look for <code>[FILL IN]</code> and <code>[CONFIRM]</code>.
            The bot treats those as unknown until you replace them.
          </div>
        )}

        <div className="bot-grid">
          {shortKeys.map((k) => (
            <TextField key={k} label={data.sections[k]} hint={HINTS[k]} value={values[k]} onChange={set(k)} max={data.limits.section} error={errors[k]} rows={8} />
          ))}
        </div>

        <div className="bot-detailed">
          <TextField
            label={data.sections.detailed}
            hint="For longer, more complex instructions: conversation steps, special cases, example replies, anything that doesn't fit above. Headings and numbered steps help."
            value={values.detailed}
            onChange={set('detailed')}
            max={data.limits.detailed}
            error={errors.detailed}
            rows={24}
          />
        </div>

        <div className="form-actions">
          {notice && <span className="muted">{notice}</span>}
          {dirty && <button className="btn" onClick={() => { setForm(null); setErrors({}); setNotice(''); }}>Discard changes</button>}
          <button className="btn btn-primary" onClick={save} disabled={saving || (!dirty && !data.is_draft)}>
            {saving ? 'Saving…' : data.is_draft && !dirty ? 'Save this draft' : 'Save instructions'}
          </button>
        </div>
      </Panel>

      <FollowUpsPanel />

      <ChatOrdersPanel />

      <AutoApprovePanel />

      <BotPicturesPanel />

      <PhotoCheckPanel instructions={values} unsaved={dirty || data.is_draft} maxPhotos={data.photo_check?.max_store_photos ?? 4} />

      <div className="grid-2">
        <TestChat instructions={values} unsaved={dirty || data.is_draft} />
        <Versions versions={data.versions} currentId={data.version_id} onRestore={restore} />
      </div>
    </>
  );
}

function TextField({ label, hint, value, onChange, max, error, rows }) {
  const count = value.length;
  return (
    <label className="field">
      <span className="field-label">{label}</span>
      <textarea value={value} onChange={onChange} rows={rows} maxLength={max} spellCheck />
      <span className="field-hint bot-hint">
        <span>{hint}</span>
        <span className={count > max * 0.9 ? 'bot-count near' : 'bot-count'}>{count.toLocaleString()} / {max.toLocaleString()}</span>
      </span>
      {error && <span className="field-error">{Array.isArray(error) ? error[0] : error}</span>}
    </label>
  );
}

function TestChat({ instructions, unsaved }) {
  const [messages, setMessages] = useState([]);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const end = useRef(null);

  useEffect(() => {
    end.current?.scrollIntoView({ block: 'nearest' });
  }, [messages, busy]);

  async function send(e) {
    e.preventDefault();
    const message = text.trim();
    if (!message || busy) return;
    const next = [...messages, { role: 'user', text: message }];
    setMessages(next);
    setText('');
    setError('');
    setBusy(true);
    try {
      const res = await api.post('/messenger-bot/test', { instructions, messages: next });
      setMessages([...next, { role: 'assistant', text: res.reply }]);
    } catch (err) {
      // Put the message back so it can be sent again.
      setMessages(messages);
      setText(message);
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Panel title="Test the bot" actions={messages.length > 0 && <button className="btn btn-ghost btn-small" onClick={() => { setMessages([]); setError(''); }}>Start over</button>} flush>
      <p className="muted small bot-test-note">
        Chat as if you were a store owner. It uses the instructions on screen{unsaved ? ', including unsaved changes' : ''}. Nothing is sent to Messenger.
        To test photos, use the photo and permit check above. Each reply uses a little Claude credit.
      </p>
      <div className="transcript bot-transcript">
        {messages.length === 0 && <p className="muted small">Try: “Hello, libre ba talaga yung trial?”</p>}
        {messages.map((m, i) => (
          <div key={i} className={`msg ${m.role === 'user' ? 'msg-user' : 'msg-assistant bot-reply'}`}>{m.text}</div>
        ))}
        {busy && <div className="muted small">The bot is typing…</div>}
        <div ref={end} />
      </div>
      {error && <div className="field-error chat-alert">{error}</div>}
      <form className="composer" onSubmit={send}>
        <textarea
          rows={2}
          value={text}
          placeholder="Type a customer message…"
          onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) send(e); }}
        />
        <button className="btn btn-primary" disabled={busy || !text.trim()}>Send</button>
      </form>
    </Panel>
  );
}

function Versions({ versions, currentId, onRestore }) {
  return (
    <Panel title="Version history" flush>
      {versions.length === 0 ? (
        <p className="muted panel-body">Nothing saved yet. Each save is kept here, so you can go back to an earlier version.</p>
      ) : (
        <table className="table">
          <thead><tr><th>Saved</th><th>By</th><th /></tr></thead>
          <tbody>
            {versions.map((v) => (
              <tr key={v.id}>
                <td>
                  {new Date(v.saved_at).toLocaleString()}
                  {v.restored_from && <div className="muted small">Restored from an earlier version</div>}
                </td>
                <td>{v.saved_by || '-'}</td>
                <td className="right">
                  {v.id === currentId ? <Badge tone="ok">In use</Badge> : <button className="btn btn-ghost btn-small" onClick={() => onRestore(v)}>Restore</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </Panel>
  );
}
