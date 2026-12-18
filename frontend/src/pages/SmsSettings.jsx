import { useState } from 'react';
import { api } from '../api.js';
import { Badge, Field, Panel, useApi } from '../components.jsx';

const HOURS = Array.from({ length: 24 }, (_, h) => h);
const MAX_STEPS = 6;
const TEXT_KEYS = ['sms_received_on', 'sms_received_message', 'sms_approved_on', 'sms_approved_message', 'sms_follow_ups', 'sms_follow_up_days', 'sms_quiet_from', 'sms_quiet_to', 'sms_answer_unknown', 'sms_daily_limit'];

function hourLabel(h) {
  return h === 0 ? '12 midnight' : h === 12 ? '12 noon' : h < 12 ? `${h} am` : `${h - 12} pm`;
}

function seen(at) {
  if (!at) return 'not seen yet';
  const minutes = Math.round((Date.now() - new Date(at).getTime()) / 60000);
  if (Number.isNaN(minutes)) return 'not seen yet';
  if (minutes < 2) return 'seen just now';
  if (minutes < 90) return `last seen ${minutes} minutes ago`;
  if (minutes < 48 * 60) return `last seen ${Math.round(minutes / 60)} hours ago`;
  return `last seen ${Math.round(minutes / 1440)} days ago`;
}

/** How many parts a plain text of this length is sent in (160 letters in one, 153 in each of several). */
function parts(text) {
  const n = String(text || '').length;
  return n <= 160 ? 1 : Math.ceil(n / 153);
}

/**
 * Settings > Text messages (SMS). An Android phone with a SIM sends and receives the texts,
 * through the app "SMS Gateway for Android". The app's password, the passphrase and the signing
 * key are entered here and never shown back.
 */
export default function SmsSettings() {
  const { data, reload } = useApi(() => api.get('/sms'), []);
  const [account, setAccount] = useState({ username: '', password: '' });
  const [passphrase, setPassphrase] = useState('');
  const [signingKey, setSigningKey] = useState('');
  const [testPhone, setTestPhone] = useState('');
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  if (!data) return null;

  async function run(fn, done) {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const result = await fn();
      if (done) setNotice(typeof done === 'function' ? done(result) : done);
      reload();
      return result;
    } catch (err) {
      setError(err.message);
      return null;
    } finally {
      setBusy(false);
    }
  }

  async function saveAccount(e) {
    e.preventDefault();
    const result = await run(
      () => api.put('/sms', { username: account.username.trim(), password: account.password }),
      (r) => (r.device_name ? `Saved. The phone “${r.device_name}” is signed in to this account.` : 'Saved. No phone is signed in to this account yet: open the app on the phone and switch on “Cloud server”, then press Check the phone.'),
    );
    if (result) setAccount({ username: '', password: '' });
  }

  async function savePassphrase(e) {
    e.preventDefault();
    const result = await run(() => api.put('/sms', { passphrase: passphrase || null }), passphrase ? 'Passphrase saved. Type the very same one into the app on the phone, or texts will not go out.' : 'Passphrase removed. Remove it in the app on the phone too.');
    if (result) setPassphrase('');
  }

  async function saveSigningKey(e) {
    e.preventDefault();
    const result = await run(() => api.put('/sms', { signing_key: signingKey || null }), signingKey ? 'Signing key saved. Texts that arrive are now checked against it.' : 'Signing key removed.');
    if (result) setSigningKey('');
  }

  async function sendTest(e) {
    e.preventDefault();
    await run(() => api.post('/sms/test', { phone: testPhone }), (r) => `Test text handed to the phone for ${r.phone}. It should arrive within a minute.`);
  }

  const ready = data.has_account && data.receiving;

  return (
    <>
      <Panel
        title="Text messages (SMS)"
        actions={data.enabled ? <Badge tone="ok">On: texts go out and the bot answers</Badge> : <Badge tone="warning">Off</Badge>}
      >
        <p className="muted bot-intro">
          An Android phone with a SIM sends and receives the texts, so customers can text back and the bot answers them.
          The phone runs the app “SMS Gateway for Android”, stays switched on, charging and online, and its SIM needs a text promo with load.
          The password, the passphrase and the signing key are stored encrypted and are never shown again after you save them.
        </p>

        <div className="manychat-steps">
          <div className="manychat-step">
            <h3>1. The phone app’s username and password</h3>
            <p className="muted small">
              In the app on the phone, switch on “Cloud server”. The app then shows a username and a password. Type them here.
              {data.has_account ? ` Saved for the username “${data.username}”.` : ' Nothing saved yet.'}
              {data.device_name ? ` Phone: “${data.device_name}”, ${seen(data.device_seen_at)}.` : data.has_account ? ' No phone is signed in to it yet.' : ''}
            </p>
            <form onSubmit={saveAccount} className="manychat-row">
              <Field label={data.has_account ? 'Replace the username' : 'Username'}>
                <input autoComplete="off" value={account.username} onChange={(e) => setAccount({ ...account, username: e.target.value })} placeholder="Username shown in the app" />
              </Field>
              <Field label="Password">
                <input type="password" autoComplete="new-password" value={account.password} onChange={(e) => setAccount({ ...account, password: e.target.value })} placeholder="Password shown in the app" />
              </Field>
              <button className="btn btn-primary" disabled={busy || account.username.trim().length < 3 || account.password.length < 6}>Save and check</button>
              {data.has_account && (
                <button type="button" className="btn" disabled={busy} onClick={() => run(() => api.post('/sms/check'), (r) => `The phone “${r.device_name}” is signed in, ${seen(r.device_seen_at)}.`)}>
                  Check the phone
                </button>
              )}
            </form>
          </div>

          <div className="manychat-step">
            <h3>2. Receive the texts customers send</h3>
            <p className="muted small">
              One press tells the phone to pass every text that arrives to this CRM. Nothing to copy or paste.
              {data.receiving ? ' Receiving is connected.' : ' Not connected yet.'} It can take a few minutes for the phone to pick this up.
            </p>
            <div className="manychat-row">
              <button type="button" className="btn" disabled={busy || !data.has_account} onClick={() => run(() => api.post('/sms/connect'), 'Receiving is connected. Give the phone a few minutes, then text its number from another phone to try it.')}>
                {data.receiving ? 'Connect receiving again' : 'Connect receiving'}
              </button>
            </div>
          </div>

          <div className="manychat-step">
            <h3>3. Send one test text</h3>
            <p className="muted small">To your own number, to see that the phone really sends. This uses one text of the SIM’s promo.</p>
            <form onSubmit={sendTest} className="manychat-row">
              <Field label="Your mobile number">
                <input inputMode="tel" value={testPhone} onChange={(e) => setTestPhone(e.target.value)} placeholder="0917 123 4567" />
              </Field>
              <button className="btn" disabled={busy || !data.has_account || testPhone.trim().length < 10}>Send the test text</button>
            </form>
          </div>

          <div className="manychat-step">
            <h3>4. Switch texts on</h3>
            <p className="muted small">
              While this is off, nothing is sent, and texts that arrive are only saved on the Conversations page.
              From the moment you switch it on, new applications and new approvals get the automatic texts below. Nothing is sent for what happened before.
            </p>
            <label className="field checkbox">
              <span>
                <input
                  type="checkbox"
                  checked={data.enabled}
                  disabled={busy || (!ready && !data.enabled)}
                  onChange={(e) => run(() => api.put('/sms', { enabled: e.target.checked }), e.target.checked ? 'Texts are on.' : 'Texts are off.')}
                />{' '}
                Send texts, and let the bot answer the texts customers send
              </span>
            </label>
            {!ready && <p className="muted small">Save the username and password and connect receiving first.</p>}
            {data.enabled && <p className="muted small">Automatic texts left for today: {data.left_today}.{data.quiet_now ? ' It is quiet hours now, so automatic texts wait.' : ''}</p>}
          </div>

          <div className="manychat-step">
            <h3>More privacy (optional)</h3>
            <p className="muted small">
              Texts you send pass through the app maker’s server on their way to the phone. With a passphrase, the message and the number are scrambled here and can only be read on your phone.
              Type the very same passphrase in the app: Settings → Encryption. {data.has_passphrase ? 'A passphrase is saved.' : 'No passphrase saved.'}
            </p>
            <form onSubmit={savePassphrase} className="manychat-row">
              <Field label={data.has_passphrase ? 'Replace the passphrase (leave empty to remove it)' : 'Passphrase (at least 8 characters)'}>
                <input type="password" autoComplete="new-password" value={passphrase} onChange={(e) => setPassphrase(e.target.value)} />
              </Field>
              <button className="btn" disabled={busy || (passphrase.length > 0 && passphrase.length < 8) || (!passphrase && !data.has_passphrase)}>{passphrase || !data.has_passphrase ? 'Save the passphrase' : 'Remove the passphrase'}</button>
            </form>
            <p className="muted small">
              The app can also sign every text it passes on. Copy the signing key from the app (Settings → Webhooks → Signing key) to make this CRM check it. {data.has_signing_key ? 'A signing key is saved.' : 'No signing key saved.'}
            </p>
            <form onSubmit={saveSigningKey} className="manychat-row">
              <Field label={data.has_signing_key ? 'Replace the signing key (leave empty to remove it)' : 'Signing key'}>
                <input type="password" autoComplete="new-password" value={signingKey} onChange={(e) => setSigningKey(e.target.value)} />
              </Field>
              <button className="btn" disabled={busy || (signingKey.length > 0 && signingKey.length < 8) || (!signingKey && !data.has_signing_key)}>{signingKey || !data.has_signing_key ? 'Save the signing key' : 'Remove the signing key'}</button>
            </form>
          </div>
        </div>

        {(notice || error) && <div className={error ? 'field-error' : 'muted'}>{error || notice}</div>}
      </Panel>

      <SmsTexts />
    </>
  );
}

/** The texts that go out on their own, and the follow-ups the AI writes. */
function SmsTexts() {
  const { data, reload } = useApi(() => api.get('/settings'), []);
  const [form, setForm] = useState(null);
  const [errors, setErrors] = useState({});
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);
  if (!data) return null;

  const values = form ?? {
    ...Object.fromEntries(TEXT_KEYS.map((k) => [k, data[k]])),
    steps: String(data.sms_follow_up_days || '').split(',').map((v) => v.trim()).filter(Boolean),
  };
  const change = (patch) => {
    setSaved(false);
    setErrors({});
    setForm({ ...values, ...patch });
  };
  const days = values.steps.map((s) => parseInt(s, 10));
  const valid = days.length > 0 && days.every((n) => Number.isInteger(n) && n >= 1 && n <= 90);

  async function submit(e) {
    e.preventDefault();
    if (!valid) {
      setErrors({ sms_follow_up_days: ['Each follow-up must be 1 to 90 days after the approval.'] });
      return;
    }
    setBusy(true);
    try {
      const { steps: _steps, ...rest } = values;
      await api.put('/settings', { ...rest, sms_follow_up_days: [...days].sort((a, b) => a - b).join(', '), sms_daily_limit: Number(values.sms_daily_limit) });
      setForm(null);
      setSaved(true);
      reload();
    } catch (err) {
      setErrors(err.errors || { sms_received_message: [err.message] });
    } finally {
      setBusy(false);
    }
  }

  const first = (k) => (Array.isArray(errors[k]) ? errors[k][0] : errors[k]);
  const count = (text) => `${String(text || '').length} letters, sent as ${parts(text)} text${parts(text) === 1 ? '' : 's'} before the names go in.`;

  return (
    <Panel title="Texts that go out on their own">
      <form onSubmit={submit} className="follow-ups">
        <p className="muted small">
          {'{store}'} becomes the store’s name and {'{name}'} the owner’s name. Plain letters only: an emoji, a peso sign or a web link is taken out before sending, and networks often block texts with links.
          The first text a number gets also says “Reply STOP kung ayaw n’yo ng text.” A customer who texts STOP gets no more of these.
        </p>

        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={!!values.sms_received_on} onChange={(e) => change({ sms_received_on: e.target.checked })} /> Text a store when its application comes in</span>
          <span className="field-hint">Goes out a few minutes after the form. If the AI check approves it right away, only the approved text goes.</span>
        </label>
        <Field label="The “we received it” text" error={first('sms_received_message')} hint={count(values.sms_received_message)}>
          <textarea rows="3" maxLength="400" value={values.sms_received_message} onChange={(e) => change({ sms_received_message: e.target.value })} />
        </Field>

        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={!!values.sms_approved_on} onChange={(e) => change({ sms_approved_on: e.target.checked })} /> Text a store when its application is approved</span>
          <span className="field-hint">Whether a person or the AI check approved it.</span>
        </label>
        <Field label="The “you are approved” text" error={first('sms_approved_message')} hint={count(values.sms_approved_message)}>
          <textarea rows="3" maxLength="400" value={values.sms_approved_message} onChange={(e) => change({ sms_approved_message: e.target.value })} />
        </Field>

        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={!!values.sms_follow_ups} onChange={(e) => change({ sms_follow_ups: e.target.checked })} /> Follow-up texts to an approved store that has not ordered yet</span>
          <span className="field-hint">
            The AI writes each one, with a new angle each time: first how the free packs are selling, then an invitation to order. They stop when the store orders or texts STOP. Switching this on starts with stores whose first follow-up is still to come, never in the middle. Each one costs about the same as one normal bot reply.
          </span>
        </label>
        <div className="follow-ups-steps">
          {values.steps.map((s, i) => (
            <div key={i} className="follow-ups-step">
              <span>Follow-up {i + 1}:</span>
              <input type="number" min="1" max="90" value={s} onChange={(e) => change({ steps: values.steps.map((v, j) => (j === i ? e.target.value : v)) })} aria-label={`Days before follow-up ${i + 1}`} />
              <span>days after the approval</span>
              {values.steps.length > 1 && <button type="button" className="btn btn-ghost btn-small" onClick={() => change({ steps: values.steps.filter((_, j) => j !== i) })}>Remove</button>}
            </div>
          ))}
          {values.steps.length < MAX_STEPS && <div><button type="button" className="btn btn-ghost btn-small" onClick={() => change({ steps: [...values.steps, String((days[days.length - 1] || 0) + 5)] })}>+ Add a follow-up</button></div>}
          {first('sms_follow_up_days') && <span className="field-error">{first('sms_follow_up_days')}</span>}
        </div>

        <div className="follow-ups-step">
          <span>No automatic texts from</span>
          <select value={values.sms_quiet_from} onChange={(e) => change({ sms_quiet_from: Number(e.target.value) })} aria-label="Quiet hours start">
            {HOURS.map((h) => <option key={h} value={h}>{hourLabel(h)}</option>)}
          </select>
          <span>to</span>
          <select value={values.sms_quiet_to} onChange={(e) => change({ sms_quiet_to: Number(e.target.value) })} aria-label="Quiet hours end">
            {HOURS.map((h) => <option key={h} value={h}>{hourLabel(h)}</option>)}
          </select>
          <span className="muted small">{Number(values.sms_quiet_from) === Number(values.sms_quiet_to) ? 'Same hour twice: texts can go out at any hour.' : 'A text due in these hours waits until they end. The bot still answers a customer who texts first, at any hour.'}</span>
        </div>

        <div className="follow-ups-step">
          <span>At most</span>
          <input type="number" min="1" max="2000" value={values.sms_daily_limit} onChange={(e) => change({ sms_daily_limit: e.target.value })} aria-label="Automatic texts a day" />
          <span>automatic texts a day</span>
          <span className="muted small">They also leave a few a minute, like a person texting, so the network does not take the SIM for a spammer.</span>
        </div>
        {first('sms_daily_limit') && <span className="field-error">{first('sms_daily_limit')}</span>}

        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={!!values.sms_answer_unknown} onChange={(e) => change({ sms_answer_unknown: e.target.checked })} /> Let the bot answer texts from numbers that are not on an application or a customer</span>
          <span className="field-hint">Off: such a text is saved on the Conversations page as “Needs a person” and the bot stays quiet, so adverts and wrong numbers do not get replies.</span>
        </label>

        <div className="form-actions">
          {saved && <span className="muted">Saved.</span>}
          <button className="btn btn-primary" disabled={!form || busy}>Save texts</button>
        </div>
      </form>
    </Panel>
  );
}
