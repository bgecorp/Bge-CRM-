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

function when(value) {
  return value ? new Date(value).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
}

function day(value) {
  return value ? new Date(value).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
}

/** Every chat the bot handles, and a test chat to try it without Messenger. */
// One customer's chats (Messenger and text messages) arrive next to each other, with the same `customer_group`.
const sameCustomer = (c, other) => c.customer_group != null && other?.customer_group === c.customer_group;

function rowClass(c, after) {
  if (c.customer_group == null) return 'clickable';
  return `clickable conv-same${sameCustomer(c, after) ? '' : ' conv-same-last'}`;
}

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
              {data.conversations.map((c, i) => (
                <tr key={c.id} className={rowClass(c, data.conversations[i + 1])} onClick={() => setOpenId(c.id)}>
                  <td>
                    <strong>{c.details?.store_name || c.customer_name || `Chat #${c.id}`}</strong>
                    <div className="muted small">{sameCustomer(c, data.conversations[i - 1]) && 'Same customer · '}<ChannelBadge channel={c.channel} />{CUSTOMER_TYPE[c.customer_type] ? ` · ${CUSTOMER_TYPE[c.customer_type]}` : ''} · {when(c.updated_at)}</div>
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

/** Where the customer is chatting: text messages are green, Messenger is blue. */
function ChannelBadge({ channel }) {
  return <Badge tone={channel === 'sms' ? 'sms' : channel === 'test' ? 'neutral' : 'messenger'}>{CHANNEL[channel] || channel}</Badge>;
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
  const [showInfo, setShowInfo] = useState(false); // small screens: the customer's information instead of the chat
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
  // The same for an order button (how many packs, is the address right).
  const tap = (value) => run(() => api.post(`/conversations/${id}/choose`, { order_button: value }));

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

  if (!c) return <Modal title="Conversation" onClose={onClose} wide className="modal-chat"><Loading error={error ? new Error(error) : null} loading={!error} /></Modal>;
  const test = c.channel === 'test';
  const sms = c.channel === 'sms';
  const real = c.channel === 'manychat' || sms;

  return (
    <Modal title={c.details?.store_name || c.customer_name || `Chat #${c.id}`} onClose={onClose} wide className="modal-chat">
      <div className="conv-head">
        <span className="conv-flags">
          <ChannelBadge channel={c.channel} />
          <Flags c={c} />
        </span>
        <span className="conv-actions">
          {sms && c.sms_replies && (
            <button className={`btn btn-small${c.sms_replies.used >= c.sms_replies.limit ? ' btn-primary' : ''}`} disabled={busy} title="For today only. After midnight the normal limit is back." onClick={() => run(() => api.put(`/conversations/${id}`, { extend_sms_limit: true }))}>
              Give {c.sms_replies.more} more texts today
            </button>
          )}
          {c.needs_human && <button className="btn btn-small" disabled={busy} onClick={() => run(() => api.put(`/conversations/${id}`, { needs_human: false }))}>Mark as handled</button>}
          <button className="btn btn-small" disabled={busy} onClick={() => run(() => api.put(`/conversations/${id}`, { bot_paused: !c.bot_paused }))}>{c.bot_paused ? 'Turn the bot back on' : 'Pause the bot here'}</button>
          <button className="btn btn-small conv-info-toggle" onClick={() => setShowInfo(!showInfo)}>{showInfo ? 'Back to the chat' : `Info and notes${c.notes?.length ? ` (${c.notes.length})` : ''}`}</button>
          {c.chat_url && <a className="btn btn-small" href={c.chat_url} target="_blank" rel="noopener noreferrer">Open in ManyChat</a>}
          <button className="btn btn-small btn-ghost" onClick={() => setDeleting(true)}>Delete</button>
        </span>
      </div>

      {/* Only the messages and the customer's information scroll: the buttons stay above them, the reply box below. */}
      <div className="conv-info">
        {!c.needs_human && c.bot_error && <div className="conv-alert">Problem on the bot’s last reply: {c.bot_error}</div>}
        {c.needs_human && <div className="conv-alert">For the team: {c.human_reason || 'no reason given'}{c.bot_error ? ` (${c.bot_error})` : ''}</div>}
        {c.bot_paused && <div className="conv-alert">The bot is off in this chat. Customer messages here wait for your staff until you turn it back on.</div>}
      </div>
      {error && <div className="field-error chat-alert">{error}</div>}

      <div className={`conv-main${showInfo ? ' show-info' : ''}`}>
        <div className="conv-chat">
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
                {m.buttons?.length > 0 && (
                  <div className="conv-form-button">
                    Sent with buttons the customer taps in Messenger:{' '}
                    {m.buttons.map((b) => (c.channel === 'test'
                      ? <button key={b.value} type="button" className="btn btn-small" disabled={busy} onClick={() => tap(b.value)}>{b.caption}</button>
                      : <span key={b.value} className="conv-choice">{b.caption}</span>))}
                  </div>
                )}
              </div>
            ))}
            {answering && <div className="muted small">The bot is typing…</div>}
            {!answering && left !== null && left > 0 && <div className="muted small">A staff member is in this chat. The bot will answer in {left}s if they don’t.</div>}
            <div ref={end} />
          </div>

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
        </div>
        <CustomerPanel c={c} checking={checking} busy={busy} run={run} />
      </div>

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

/** The right side of a chat: who the customer is, what they sent and ordered, and the team's own notes. */
function CustomerPanel({ c, checking, busy, run }) {
  const [note, setNote] = useState('');
  const [removing, setRemoving] = useState(null);
  const sms = c.channel === 'sms';
  const d = c.details || {};
  const phone = c.mobile || d.phone;

  async function add(e) {
    e.preventDefault();
    if (busy || !note.trim()) return;
    if (await run(() => api.post(`/conversations/${c.id}/notes`, { text: note.trim() }))) setNote('');
  }

  return (
    <aside className="conv-side">
      <section>
        <h3>Customer</h3>
        <dl>
          <Row label="Store">{d.store_name}</Row>
          <Row label="Store type">{d.store_type && (CATEGORY_LABELS[d.store_type] || d.store_type)}</Row>
          <Row label="Full name">{d.owner_name || (d.store_name ? null : c.customer_name)}</Row>
          <Row label="Phone">{phone && <a href={`tel:${phone}`}>{phone}</a>}</Row>
          <Row label="Address">{d.address}</Row>
          <Row label="Company">{d.agent_company}</Row>
          <Row label="Area covered">{d.agent_area}</Row>
          <Row label="Kind">{CUSTOMER_TYPE[c.customer_type] || (sms ? null : 'Not known yet')}</Row>
          <Row label="Chat">{CHANNEL[c.channel] || c.channel}, since {day(c.created_at)}</Row>
        </dl>
      </section>

      <section>
        <h3>Notes</h3>
        <form onSubmit={add}>
          <textarea rows={2} maxLength={2000} value={note} placeholder="Write a note about this customer…" aria-label="New note" onChange={(e) => setNote(e.target.value)} />
          <div className="conv-note-add">
            <span className="muted small">Only your team sees this.</span>
            <button className="btn btn-small btn-primary" disabled={busy || !note.trim()}>Save Note</button>
          </div>
        </form>
        {c.notes?.map((n) => (
          <div key={n.id} className="conv-side-note">
            <div className="conv-side-note-text">{n.text}</div>
            <div className="conv-side-note-foot muted small">
              <span>{n.by || 'Deleted account'} · {when(n.created_at)}</span>
              <button type="button" className="btn btn-ghost btn-small" onClick={() => setRemoving(n)}>Delete</button>
            </div>
          </div>
        ))}
      </section>

      {(c.application || c.form_sent_at || c.form_submitted_at) && (
        <section>
          <h3>Application</h3>
          <dl>
            <Row label="Status">{c.application && <><Link to="/applications">{c.application.status[0].toUpperCase() + c.application.status.slice(1)}</Link>{c.application.reviewed_at && `, ${day(c.application.reviewed_at)}`}</>}</Row>
            <Row label="Sent">{c.application && day(c.application.created_at)}</Row>
            <Row label="Photo check">{checking ? 'Claude is checking the photos…' : c.application?.checked_at ? 'Done' : null}</Row>
            <Row label="Form">
              {(c.form_sent_at || c.form_submitted_at) && <>
                {c.form_submitted_at ? `Filled in ${when(c.form_submitted_at)}` : `${c.customer_type ? 'Button' : 'Three buttons'} sent ${when(c.form_sent_at)}, not filled in yet`}
                {c.form_path && <><br /><a href={c.form_path} target="_blank" rel="noopener noreferrer">Open the customer’s form</a></>}
              </>}
            </Row>
          </dl>
        </section>
      )}

      {c.orders?.length > 0 && (
        <section>
          <h3>Orders from this chat</h3>
          {c.orders.map((o) => (
            <div key={o.order_number} className="conv-side-item">
              <Link to="/web-orders">{o.order_number}</Link>
              <div className="muted small">{o.packs} packs · {money(o.total)} · {WEB_ORDER_STATUS[o.status]?.label || o.status}</div>
            </div>
          ))}
        </section>
      )}

      {(c.sms_replies || c.follow_ups_stopped || c.follow_up_due_at) && (
        <section>
          <h3>Bot</h3>
          <dl>
            <Row label="Texts today">{c.sms_replies && `${c.sms_replies.used} of ${c.sms_replies.limit}`}</Row>
            <Row label="Follow-ups">
              {c.follow_ups_stopped ? 'Stopped: the customer is not interested or asked to stop'
                : c.follow_up_due_at ? `${c.follow_ups_sent} sent. Next one ${when(c.follow_up_due_at)} if the customer stays quiet` : null}
            </Row>
          </dl>
        </section>
      )}

      {removing && (
        <ConfirmDelete
          title="Delete this note?"
          message="The note is removed for good."
          onClose={() => setRemoving(null)}
          onConfirm={async () => { await run(() => api.del(`/conversations/${c.id}/notes/${removing.id}`)); setRemoving(null); }}
        />
      )}
    </aside>
  );
}

/** One line of the customer's information. Nothing to show, no line. */
function Row({ label, children }) {
  return children ? <><dt>{label}</dt><dd>{children}</dd></> : null;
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
