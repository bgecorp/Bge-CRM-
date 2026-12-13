import { useState } from 'react';
import { api } from '../api.js';
import { Badge, Field, Panel, useApi } from '../components.jsx';

/**
 * Settings > ManyChat connection. ManyChat carries the Messenger chats; the bot here writes
 * every reply. The key and the shared secret are entered here and never shown back.
 */
export default function ManyChatSettings() {
  const { data, reload } = useApi(() => api.get('/manychat'), []);
  const [key, setKey] = useState('');
  const [secret, setSecret] = useState('');
  const [copied, setCopied] = useState('');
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
      setError(err.errors?.api_key?.[0] || err.message);
      return null;
    } finally {
      setBusy(false);
    }
  }

  async function saveKey(e) {
    e.preventDefault();
    const result = await run(() => api.put('/manychat', { api_key: key.trim() }), (r) => (r.page_name ? `Key saved. It works for the Page “${r.page_name}”.` : 'Key saved.'));
    if (result) setKey('');
  }

  async function makeSecret() {
    if (data.has_secret && !window.confirm('Make a new secret? The old one stops working, so ManyChat must be given the new one before chats can come in again.')) return;
    const result = await run(() => api.post('/manychat/secret'), 'New secret made. Copy it into ManyChat now; it is shown only once.');
    if (result) setSecret(result.secret);
  }

  async function copy(text, what) {
    await navigator.clipboard.writeText(text);
    setCopied(what);
    setTimeout(() => setCopied(''), 2000);
  }

  const ready = data.has_api_key && data.has_secret;

  return (
    <Panel
      title="ManyChat connection"
      actions={data.enabled ? <Badge tone="ok">On: the bot answers real chats</Badge> : <Badge tone="warning">Off</Badge>}
    >
      <p className="muted bot-intro">
        ManyChat passes each Messenger message from your Page to this CRM, and sends the bot’s reply back to the customer.
        The key and the secret are stored encrypted and are never shown again after you save them.
      </p>

      <div className="manychat-steps">
        <div className="manychat-step">
          <h3>1. ManyChat API key</h3>
          <p className="muted small">
            In ManyChat: Settings → API → Generate your API key. Paste it here.
            {data.has_api_key ? ' A key is saved.' : ' No key saved yet.'}
            {data.has_api_key && data.page_name ? ` It belongs to the Page “${data.page_name}”.` : ''}
          </p>
          <form onSubmit={saveKey} className="manychat-row">
            <Field label={data.has_api_key ? 'Replace the key' : 'API key'}>
              <input type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} placeholder="Paste the ManyChat API key" />
            </Field>
            <button className="btn btn-primary" disabled={busy || key.trim().length < 10}>Save and check</button>
            {data.has_api_key && (
              <button type="button" className="btn" disabled={busy} onClick={() => run(() => api.post('/manychat/check'), (r) => `The key works for the Page “${r.page_name}”.`)}>
                Check again
              </button>
            )}
          </form>
        </div>

        <div className="manychat-step">
          <h3>2. Where ManyChat sends messages</h3>
          <p className="muted small">In ManyChat’s Default Reply, the External Request action posts to this address, with the secret in a header named <code>X-BGE-Secret</code>.</p>
          <div className="manychat-row">
            <code className="manychat-url">{data.incoming_url}</code>
            <button type="button" className="btn btn-small" onClick={() => copy(data.incoming_url, 'url')}>{copied === 'url' ? 'Copied' : 'Copy address'}</button>
          </div>
          <div className="manychat-row">
            {secret ? (
              <>
                <code className="manychat-url">{secret}</code>
                <button type="button" className="btn btn-small" onClick={() => copy(secret, 'secret')}>{copied === 'secret' ? 'Copied' : 'Copy secret'}</button>
              </>
            ) : (
              <span className="muted small">{data.has_secret ? 'A secret is set. It can’t be shown again; make a new one if you need it.' : 'No secret yet.'}</span>
            )}
            <button type="button" className="btn btn-small" disabled={busy} onClick={makeSecret}>{data.has_secret ? 'Make a new secret' : 'Make the secret'}</button>
          </div>
        </div>

        <div className="manychat-step">
          <h3>3. Let the bot answer real chats</h3>
          <p className="muted small">
            While this is off, messages that arrive are saved on the Conversations page but the bot does not reply, so your staff answer them.
          </p>
          <label className="field checkbox">
            <span>
              <input
                type="checkbox"
                checked={data.enabled}
                disabled={busy || (!ready && !data.enabled)}
                onChange={(e) => run(() => api.put('/manychat', { enabled: e.target.checked }), e.target.checked ? 'The bot now answers real Messenger chats.' : 'The bot no longer answers real chats.')}
              />{' '}
              The bot answers real Messenger chats
            </span>
          </label>
          {!ready && <p className="muted small">Save the key and make the secret first.</p>}
        </div>
      </div>

      {(notice || error) && <div className={error ? 'field-error' : 'muted'}>{error || notice}</div>}
    </Panel>
  );
}
