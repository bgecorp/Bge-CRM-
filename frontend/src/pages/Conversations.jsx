import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ImagePlus } from 'lucide-react';
import { API_BASE, api, qs } from '../api.js';
import { getToken } from '../auth.js';
import { CATEGORY_LABELS, money } from '../format.js';
import { Badge, ConfirmDelete, Empty, Loading, Modal, PageHeader, Panel, useApi } from '../components.jsx';
import { prepare } from './PhotoCheckPanel.jsx';
import { WEB_ORDER_STATUS } from './WebOrders.jsx';

const FILTERS = [['', 'All', 'all'], ['needs_human', 'Needs a person', 'needs_human'], ['paused', 'Bot paused', 'paused']];
const SENDER = { customer: 'Customer', bot: 'Bot', staff: 'Staff' };
const CHANNEL = { test: 'Test chat', messenger: 'Messenger', manychat: 'Messenger', sms: 'Text (SMS)' };
// Who the customer said they are, from the three buttons the bot sends first.
const CUSTOMER_TYPE = { sari_sari: 'Sari-sari store owner', grocery: 'Grocery store owner', agent: 'Distributor agent' };
const CHOICES = [['sari_sari', 'Sarisari Store Owner'], ['grocery', 'Grocery Store Owner'], ['agent', 'Distributor Agent']];
const DETAIL_LABELS = { store_name: 'store name', store_type: 'store type', owner_name: 'full name', phone: 'phone', address: 'address', agent_company: 'company', agent_area: 'area covered' };

function when(value) {
  return value ? new Date(value).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
}

/** Every chat the bot handles, and a test chat to try it without Messenger. */
export default function Conversations() {
  const [filter, setFilter] = useState('');
  const params = qs({ filter });
  const { data, error, loading, reload } = useApi(() => api.get('/conversations' + params), [params]);
  // /conversations?open=12 opens that chat straight away (the link on a web order).
  const [search, setSearch] = useSearchParams();
  const [openId, setOpenId] = useState(() => Number(search.get('open')) || null);
  const [starting, setStarting] = useState(false);

  async function startTest() {
    setStarting(true);
    try {
      const c = await api.post('/conversations/test');
      setOpenId(c.id);
      reload();
    } finally {
      setStarting(false);
    }
  }

  return (
    <>
      <PageHeader title="Conversations" subtitle="Chats the Messenger bot handles. Every customer message gets an answer, from your staff or from the bot.">
        <button className="btn btn-primary" onClick={startTest} disabled={starting}>New test chat</button>
      </PageHeader>

      {data && <WaitSetting seconds={data.staff_wait_seconds} onSaved={reload} />}

      <div className="toolbar">
        <div className="tabs">
          {FILTERS.map(([key, label, count]) => (
            <button key={key} className={filter === key ? 'tab active' : 'tab'} onClick={() => setFilter(key)}>
              {label} <span className="tab-count">{data?.counts?.[count] ?? 0}</span>
            </button>
          ))}
        </div>
      </div>

      <Panel flush>
        {data && !data.messenger_on && (
          <p className="notice">
            The bot is not answering real Messenger chats yet. Turn it on in <Link to="/settings">Settings → ManyChat connection</Link>.
            Until then, use a test chat to play the customer and the staff member.
          </p>
        )}
        <Loading error={error} loading={loading && !data} />
        {data && data.conversations.length === 0 && <Empty>No conversations here yet.</Empty>}
        {data && data.conversations.length > 0 && (
          <table className="table">
            <thead><tr><th>Customer</th><th>Last message</th><th>Status</th><th aria-label="Actions" /></tr></thead>
            <tbody>
              {data.conversations.map((c) => (
                <tr key={c.id} className="clickable" onClick={() => setOpenId(c.id)}>
                  <td>
                    <strong>{c.details?.store_name || c.customer_name || `Chat #${c.id}`}</strong>
                    <div className="muted small">{CHANNEL[c.channel] || c.channel}{CUSTOMER_TYPE[c.customer_type] ? ` · ${CUSTOMER_TYPE[c.customer_type]}` : ''} · {when(c.updated_at)}</div>
                  </td>
                  <td className="conv-last">
                    {c.last_sender && <span className="muted small">{SENDER[c.last_sender]}: </span>}
                    {c.last_text || (c.last_sender ? 'Picture' : <span className="muted">No messages yet</span>)}
                  </td>
                  <td className="keep"><Flags c={c} /></td>
                  <td className="right"><button className="btn btn-small" onClick={(e) => { e.stopPropagation(); setOpenId(c.id); }}>Open</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Panel>

      {openId && <Chat id={openId} onClose={() => { setOpenId(null); if (search.has('open')) setSearch({}, { replace: true }); reload(); }} />}
    </>
  );
}

function Flags({ c }) {
  return (
    <span className="conv-flags">
      {c.needs_human && <Badge tone="danger">Needs a person</Badge>}
      {c.bot_paused && <Badge tone="warning">Bot paused</Badge>}
      {c.application && <Badge tone={c.application.status === 'new' ? 'warning' : c.application.status === 'approved' ? 'ok' : 'neutral'}>Application: {c.application.status}</Badge>}
      {!c.bot_paused && !c.application && <Badge tone="ok">Bot answering</Badge>}
    </span>
  );
}

function WaitSetting({ seconds, onSaved }) {
  const [value, setValue] = useState(seconds);
  const [state, setState] = useState('');
  useEffect(() => { setValue(seconds); }, [seconds]);

  async function save(e) {
    e.preventDefault();
    setState('saving');
    try {
      await api.put('/settings', { messenger_staff_wait_seconds: Number(value) });
      setState('saved');
      onSaved();
    } catch (err) {
      setState(err.message);
    }
  }

  return (
    <form className="conv-wait" onSubmit={save}>
      <span>
        When a staff member is replying in a chat, the bot gives them
        <input type="number" min="0" max="3600" value={value} onChange={(e) => { setValue(e.target.value); setState(''); }} aria-label="Seconds the bot waits for staff" />
        seconds to answer a new customer message. After that the bot answers, so the customer is never left waiting.
      </span>
      {Number(value) !== seconds && <button className="btn btn-small btn-primary" disabled={state === 'saving'}>Save</button>}
      {state === 'saved' && Number(value) === seconds && <span className="muted small">Saved.</span>}
      {state && state !== 'saved' && state !== 'saving' && <span className="field-error">{state}</span>}
    </form>
  );
}

function Chat({ id, onClose }) {
  const [c, setC] = useState(null);
  const [error, setError] = useState('');
  const [text, setText] = useState('');
  const [image, setImage] = useState(null);
  const [as, setAs] = useState('customer');
  const [busy, setBusy] = useState(false);
  const [answering, setAnswering] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [now, setNow] = useState(Date.now());
  const offset = useRef(0); // server clock minus this device's clock
  const end = useRef(null);

  const take = useCallback((data) => {
    offset.current = new Date(data.server_time).getTime() - Date.now();
    setC(data);
  }, []);

  useEffect(() => {
    api.get(`/conversations/${id}`).then(take).catch((err) => setError(err.message));
  }, [id, take]);

  useEffect(() => {
    end.current?.scrollIntoView({ block: 'nearest' });
  }, [c?.messages?.length, answering]);

  // While a reply is waiting, tick each second; when its time comes, ask the bot to answer.
  const due = c?.answer_due_at ? new Date(c.answer_due_at).getTime() - offset.current : null;
  const left = due === null ? null : Math.max(0, Math.ceil((due - now) / 1000));
  useEffect(() => {
    if (due === null || answering) return undefined;
    const timer = setTimeout(async () => {
      if (Date.now() < due) {
        setNow(Date.now());
        return;
      }
      setAnswering(true);
      try {
        take(await api.post(`/conversations/${id}/answer`));
      } catch (err) {
        setError(err.message);
      } finally {
        setAnswering(false);
        setNow(Date.now());
      }
    }, Math.min(1000, Math.max(50, due - Date.now())));
    return () => clearTimeout(timer);
  }, [due, now, answering, id, take]);

  // A real chat changes on its own (the customer writes, the bot answers), so keep looking.
  const live = c && c.channel !== 'test';
  useEffect(() => {
    if (!live) return undefined;
    const timer = setInterval(() => api.get(`/conversations/${id}`).then(take).catch(() => {}), 5000);
    return () => clearInterval(timer);
  }, [live, id, take]);

  // The photo check finishes a little after the reply; look again until it shows.
  const checking = c?.application?.status === 'new' && !c.application.checked_at && !c.application.check_error;
  useEffect(() => {
    if (!checking) return undefined;
    const timer = setInterval(() => api.get(`/conversations/${id}`).then(take).catch(() => {}), 5000);
    return () => clearInterval(timer);
  }, [checking, id, take]);

  async function run(action) {
    setBusy(true);
    setError('');
    try {
      take(await action());
      setNow(Date.now());
      return true;
    } catch (err) {
      setError(err.message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  // In a test chat, tap one of the three "who are you" buttons as the customer would in Messenger.
  const choose = (type) => run(() => api.post(`/conversations/${id}/choose`, { customer_type: type }));

  async function send(e) {
    e.preventDefault();
    const message = text.trim();
    if (busy || (!message && !image)) return;
    const ok = await run(() => (as === 'staff' || c.channel !== 'test'
      ? api.post(`/conversations/${id}/staff-message`, { text: message })
      : api.post(`/conversations/${id}/customer-message`, { text: message || null, image: image ? { media_type: image.media_type, data: image.data } : null })));
    if (ok) {
      setText('');
      setImage(null);
    }
  }

  async function pick(e) {
    const file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    try {
      setImage(await prepare(file));
      setError('');
    } catch (err) {
      setError(err.message);
    }
  }

  if (!c) return <Modal title="Conversation" onClose={onClose} wide><Loading error={error ? new Error(error) : null} loading={!error} /></Modal>;
  const test = c.channel === 'test';
  const sms = c.channel === 'sms';
  const real = c.channel === 'manychat' || sms;

  return (
    <Modal title={c.details?.store_name || c.customer_name || `Chat #${c.id}`} onClose={onClose} wide>
      <div className="conv-head">
        <Flags c={c} />
        <span className="conv-actions">
          {sms && c.sms_replies && (
            <button className={`btn btn-small${c.sms_replies.used >= c.sms_replies.limit ? ' btn-primary' : ''}`} disabled={busy} title="For today only. After midnight the normal limit is back." onClick={() => run(() => api.put(`/conversations/${id}`, { extend_sms_limit: true }))}>
              Give {c.sms_replies.more} more texts today
            </button>
          )}
          {c.needs_human && <button className="btn btn-small" disabled={busy} onClick={() => run(() => api.put(`/conversations/${id}`, { needs_human: false }))}>Mark as handled</button>}
          <button className="btn btn-small" disabled={busy} onClick={() => run(() => api.put(`/conversations/${id}`, { bot_paused: !c.bot_paused }))}>{c.bot_paused ? 'Turn the bot back on' : 'Pause the bot here'}</button>
          {c.chat_url && <a className="btn btn-small" href={c.chat_url} target="_blank" rel="noopener noreferrer">Open in ManyChat</a>}
          <button className="btn btn-small btn-ghost" onClick={() => setDeleting(true)}>Delete</button>
        </span>
      </div>

      {!c.needs_human && c.bot_error && <div className="conv-alert">Problem on the bot’s last reply: {c.bot_error}</div>}
      {c.needs_human && <div className="conv-alert">For the team: {c.human_reason || 'no reason given'}{c.bot_error ? ` (${c.bot_error})` : ''}</div>}
      {c.bot_paused && <div className="conv-alert">The bot is off in this chat. Customer messages here wait for your staff until you turn it back on.</div>}
      {c.application && (
        <div className="conv-note">
          Application sent to the team: <Link to="/applications">{c.application.store_name}</Link> ({c.application.status}).
          {checking ? ' Claude is checking the photos…' : c.application.checked_at ? ' Photo check done.' : ''}
        </div>
      )}
      {c.orders?.length > 0 && (
        <div className="conv-note">
          {c.orders.length === 1 ? 'Order' : 'Orders'} from this chat:{' '}
          {c.orders.map((o, i) => <span key={o.order_number}>{i > 0 && ', '}{o.order_number} ({o.packs} packs, {money(o.total)}, {WEB_ORDER_STATUS[o.status]?.label.toLowerCase() || o.status})</span>)}.{' '}
          <Link to="/web-orders">Web Orders</Link>
        </div>
      )}
      <div className="conv-note muted small">
        {sms
          ? <>Text messages (SMS) with the mobile number <strong>{c.mobile || 'not known'}</strong>.{c.sms_replies && <> Bot texts today: <strong>{c.sms_replies.used} of {c.sms_replies.limit}</strong>.</>}</>
          : <>Kind of customer: {CUSTOMER_TYPE[c.customer_type] ? <strong>{CUSTOMER_TYPE[c.customer_type]}</strong> : 'not known yet (the customer has not tapped one of the three buttons)'}</>}
      </div>
      {c.details && Object.keys(c.details).length > 0 && (
        <div className="conv-note muted small">
          Saved details: {Object.keys(DETAIL_LABELS).filter((k) => c.details[k]).map((k) => `${DETAIL_LABELS[k]}: ${k === 'store_type' ? (CATEGORY_LABELS[c.details[k]] || c.details[k]) : c.details[k]}`).join(' · ')}
        </div>
      )}
      {(c.form_sent_at || c.form_submitted_at) && (
        <div className="conv-note muted small">
          {c.customer_type === 'agent' ? 'Agent form' : 'Application form'}: {c.form_submitted_at ? `filled in by the customer, ${when(c.form_submitted_at)}` : `${c.customer_type ? 'button' : 'three buttons'} sent ${when(c.form_sent_at)}, not filled in yet`}.
          {c.form_path && <> <a href={c.form_path} target="_blank" rel="noopener noreferrer">Open the customer’s form</a></>}
        </div>
      )}

      {c.follow_ups_stopped && <div className="conv-note muted small">Follow-up messages: stopped, because the customer said they are not interested or asked the bot to stop.</div>}
      {!c.follow_ups_stopped && c.follow_up_due_at && (
        <div className="conv-note muted small">
          Follow-up messages: {c.follow_ups_sent} sent since the customer last wrote. The next one goes out {when(c.follow_up_due_at)} if the customer stays quiet.
        </div>
      )}

      <div className="transcript conv-transcript">
        {c.messages.length === 0 && <p className="muted small">Type a message as the customer to begin. Try: “Hello, paano mag-apply sa free trial?”</p>}
        {c.messages.map((m) => (
          <div key={m.id} className={`msg conv-${m.sender}`}>
            <div className="conv-who">{SENDER[m.sender]}{m.follow_up ? ' · follow-up' : ''} · {when(m.created_at)}</div>
            {m.has_image && <ChatImage conversationId={c.id} messageId={m.id} label={m.image_label} />}
            {m.image_label && <div className="conv-form-button">Picture sent by the bot: “{m.image_label}”</div>}
            {m.text}
            {m.has_form && <div className="conv-form-button">Sent with the button “Sagutan ang Form”</div>}
            {m.has_choice && (
              <div className="conv-form-button">
                Sent with three buttons the customer taps in Messenger:{' '}
                {CHOICES.map(([type, label]) => (c.channel === 'test'
                  ? <button key={type} type="button" className="btn btn-small" disabled={busy} onClick={() => choose(type)}>{label}</button>
                  : <span key={type} className="conv-choice">{label}</span>))}
              </div>
            )}
          </div>
        ))}
        {answering && <div className="muted small">The bot is typing…</div>}
        {!answering && left !== null && left > 0 && <div className="muted small">A staff member is in this chat. The bot will answer in {left}s if they don’t.</div>}
        <div ref={end} />
      </div>

      {error && <div className="field-error chat-alert">{error}</div>}

      {test ? (
        <form className="conv-composer" onSubmit={send}>
          <div className="conv-as">
            <span className="muted small">Send as</span>
            <button type="button" className={as === 'customer' ? 'tab active' : 'tab'} onClick={() => setAs('customer')}>Customer</button>
            <button type="button" className={as === 'staff' ? 'tab active' : 'tab'} onClick={() => { setAs('staff'); setImage(null); }}>Staff member</button>
            {image && <span className="conv-attached"><img src={image.preview} alt="" /> <button type="button" className="btn btn-ghost btn-small" onClick={() => setImage(null)}>Remove</button></span>}
          </div>
          <div className="composer">
            {as === 'customer' && (
              <label className="btn conv-attach" title="Attach a picture">
                <input type="file" accept="image/jpeg,image/png,image/webp" onChange={pick} hidden />
                <ImagePlus size={18} />
              </label>
            )}
            <textarea
              rows={2}
              value={text}
              placeholder={as === 'staff' ? 'Reply as a staff member (as if from Business Suite)…' : 'Type a customer message, or attach a store photo or permit…'}
              onChange={(e) => setText(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) send(e); }}
            />
            <button className="btn btn-primary" disabled={busy || (!text.trim() && !image)}>Send</button>
          </div>
        </form>
      ) : real ? (
        <form className="conv-composer" onSubmit={send}>
          <p className="muted small conv-readonly">
            {sms
              ? 'Reply here and the customer gets it as a text message from your phone’s SIM. Plain letters only: no emoji, no links. The bot then waits for you before it answers their next text.'
              : 'Reply here and the customer gets it in Messenger. The bot then waits for you before it answers their next message. Replies typed in Meta Business Suite also reach the customer, but the bot cannot see them, so pause the bot here first.'}
          </p>
          <div className="composer">
            <textarea
              rows={2}
              maxLength={sms ? 600 : 2000}
              value={text}
              placeholder="Reply to the customer as a staff member…"
              onChange={(e) => setText(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) send(e); }}
            />
            <button className="btn btn-primary" disabled={busy || !text.trim()}>Send</button>
          </div>
        </form>
      ) : (
        <p className="muted small conv-readonly">This chat came from an older connection. It can be read here, but not replied to.</p>
      )}

      {deleting && (
        <ConfirmDelete
          title="Delete this conversation?"
          message="The messages and pictures in this chat are removed for good. An application already sent to the team stays."
          onClose={() => setDeleting(false)}
          onConfirm={async () => { await api.del(`/conversations/${id}`); onClose(); }}
        />
      )}
    </Modal>
  );
}

function ChatImage({ conversationId, messageId, label }) {
  const [url, setUrl] = useState(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let objectUrl;
    let cancelled = false;
    fetch(`${API_BASE}/conversations/${conversationId}/messages/${messageId}/image`, { headers: { Authorization: `Bearer ${getToken()}` } })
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
  }, [conversationId, messageId]);

  if (failed) return <div className="conv-image conv-image-missing">{label ? 'This picture was removed from the bot’s pictures since' : 'Picture could not be loaded'}</div>;
  if (!url) return <div className="conv-image conv-image-missing">Loading…</div>;
  return <a className="conv-image" href={url} target="_blank" rel="noreferrer"><img src={url} alt={label ? `Sent by the bot: ${label}` : 'Sent by the customer'} /></a>;
}
