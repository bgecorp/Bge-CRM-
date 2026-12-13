import { useRef, useState } from 'react';
import { api, API_BASE } from '../api.js';
import { Panel, useApi } from '../components.jsx';
import { prepare } from './PhotoCheckPanel.jsx';

const EMPTY = { name: '', send_when: '' };

/** Settings > Pictures the bot can send: the owner's pictures, each with a line on when to send it. */
export default function BotPicturesPanel() {
  const { data, reload } = useApi(() => api.get('/bot-pictures'), []);
  const [form, setForm] = useState(EMPTY);
  const [image, setImage] = useState(null);
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const picker = useRef(null);

  if (!data) return null;
  const full = data.pictures.length >= data.max;

  async function pick(e) {
    const file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    setNotice('');
    try {
      setImage(await prepare(file));
    } catch (err) {
      setNotice(err.message);
    }
  }

  async function add(e) {
    e.preventDefault();
    if (!image) {
      setNotice('Choose a picture first.');
      return;
    }
    setBusy(true);
    try {
      await api.post('/bot-pictures', { ...form, image: { media_type: image.media_type, data: image.data } });
      setForm(EMPTY);
      setImage(null);
      setErrors({});
      setNotice('Added. The bot can send this picture now.');
      reload();
    } catch (err) {
      setErrors(err.errors || {});
      setNotice(err.message);
    } finally {
      setBusy(false);
    }
  }

  const first = (e) => (Array.isArray(e) ? e[0] : e);

  return (
    <Panel title="Pictures the bot can send">
      <p className="muted bot-intro">
        Pictures the bot can send in Messenger, for example your celebrity models or a screenshot of your sales.
        For each one, say when the bot should send it. The bot picks the ones that fit the chat, up to {data.per_reply} with one reply,
        and does not send the same picture twice in a chat unless the customer asks.
      </p>

      {data.pictures.length === 0 && <p className="muted">No pictures yet. Add the first one below.</p>}
      <div className="bot-pictures">
        {data.pictures.map((p) => <PictureRow key={p.id} picture={p} onChanged={reload} />)}
      </div>

      <form className="bot-picture-add bordered-top" onSubmit={add}>
        <div className="bot-picture-thumb">
          {image ? <img src={image.preview} alt="The picture you chose" /> : <span className="muted small">No picture chosen</span>}
        </div>
        <div className="bot-picture-fields">
          <input ref={picker} type="file" accept="image/jpeg,image/png,image/webp" hidden onChange={pick} />
          <div>
            <button type="button" className="btn btn-small" disabled={full} onClick={() => picker.current.click()}>{image ? 'Choose another picture' : 'Choose picture'}</button>
            {full && <span className="muted small"> The bot can keep up to {data.max} pictures. Remove one first.</span>}
          </div>
          <label className="field">
            <span className="field-label">Name</span>
            <input value={form.name} maxLength={80} placeholder="Our celebrity models" onChange={(e) => setForm({ ...form, name: e.target.value })} required />
            {errors.name && <span className="field-error">{first(errors.name)}</span>}
          </label>
          <label className="field">
            <span className="field-label">When should the bot send it?</span>
            <textarea rows={2} value={form.send_when} maxLength={300} placeholder="When the customer asks who drinks or endorses LongLife, or when you mention our celebrity models" onChange={(e) => setForm({ ...form, send_when: e.target.value })} required />
            {errors.send_when && <span className="field-error">{first(errors.send_when)}</span>}
          </label>
          {errors.image && <span className="field-error">{first(errors.image)}</span>}
          <div className="form-actions">
            {notice && <span className="muted">{notice}</span>}
            <button className="btn btn-primary" disabled={busy || full}>{busy ? 'Adding…' : 'Add picture'}</button>
          </div>
        </div>
      </form>
    </Panel>
  );
}

function PictureRow({ picture, onChanged }) {
  const [form, setForm] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const values = form ?? { name: picture.name, send_when: picture.send_when };
  const src = `${API_BASE}/bot-pictures/${picture.file}`;

  async function save() {
    setBusy(true);
    try {
      await api.put(`/bot-pictures/${picture.id}`, values);
      setForm(null);
      setError('');
      onChanged();
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (!window.confirm(`Remove the picture “${picture.name}”? The bot will stop sending it.`)) return;
    setBusy(true);
    try {
      await api.del(`/bot-pictures/${picture.id}`);
      onChanged();
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  }

  return (
    <div className="bot-picture">
      <a className="bot-picture-thumb" href={src} target="_blank" rel="noreferrer"><img src={src} alt={picture.name} /></a>
      <div className="bot-picture-fields">
        <label className="field">
          <span className="field-label">Name</span>
          <input value={values.name} maxLength={80} onChange={(e) => setForm({ ...values, name: e.target.value })} />
        </label>
        <label className="field">
          <span className="field-label">When should the bot send it?</span>
          <textarea rows={2} value={values.send_when} maxLength={300} onChange={(e) => setForm({ ...values, send_when: e.target.value })} />
        </label>
        {error && <span className="field-error">{error}</span>}
        <div className="form-actions">
          {form && <button type="button" className="btn btn-small" disabled={busy} onClick={() => { setForm(null); setError(''); }}>Discard changes</button>}
          {form && <button type="button" className="btn btn-primary btn-small" disabled={busy || !values.name.trim() || !values.send_when.trim()} onClick={save}>Save</button>}
          <button type="button" className="btn btn-ghost btn-small" disabled={busy} onClick={remove}>Remove</button>
        </div>
      </div>
    </div>
  );
}
