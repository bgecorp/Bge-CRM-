import { useState } from 'react';
import { api } from '../api.js';
import { Badge, Panel } from '../components.jsx';

// Claude reads pictures best at about this size; bigger ones only cost more and upload slower.
const MAX_SIDE = 1568;

/** Shrinks a picture in the browser and returns it as a base64 JPEG. */
export async function prepare(file) {
  let bitmap;
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    throw new Error(`“${file.name}” could not be opened. Use a JPG or PNG picture (iPhone HEIC photos need converting first).`);
  }
  const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.round(bitmap.width * scale);
  canvas.height = Math.round(bitmap.height * scale);
  canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close?.();
  const url = canvas.toDataURL('image/jpeg', 0.85);
  return { name: file.name, preview: url, media_type: 'image/jpeg', data: url.slice(url.indexOf(',') + 1) };
}

const CONFIDENCE = { high: ['ok', 'Very sure'], medium: ['warning', 'Fairly sure'], low: ['danger', 'Not sure'] };

export default function PhotoCheckPanel({ instructions, unsaved, maxPhotos }) {
  const [photos, setPhotos] = useState([]);
  const [permit, setPermit] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [result, setResult] = useState(null);

  async function addPhotos(e) {
    const files = [...e.target.files];
    e.target.value = '';
    setError('');
    setResult(null);
    try {
      const added = await Promise.all(files.map(prepare));
      const all = [...photos, ...added];
      if (all.length > maxPhotos) setError(`Only the first ${maxPhotos} store photos are used.`);
      setPhotos(all.slice(0, maxPhotos));
    } catch (err) {
      setError(err.message);
    }
  }

  async function addPermit(e) {
    const file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    setError('');
    setResult(null);
    try {
      setPermit(await prepare(file));
    } catch (err) {
      setError(err.message);
    }
  }

  async function check() {
    setBusy(true);
    setError('');
    setResult(null);
    const strip = ({ media_type, data }) => ({ media_type, data });
    try {
      setResult(await api.post('/messenger-bot/photo-check', { instructions, store_photos: photos.map(strip), permit: permit ? strip(permit) : null }));
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  function clear() {
    setPhotos([]);
    setPermit(null);
    setResult(null);
    setError('');
  }

  return (
    <Panel title="Test the photo and permit check" actions={(photos.length > 0 || permit) && <button className="btn btn-ghost btn-small" onClick={clear}>Clear</button>}>
      <p className="muted small bot-photo-note">
        Upload what a store owner would send. Claude picks the store type from your <strong>Store type guide</strong> and reads the permit
        {unsaved ? ', using the instructions on screen (including unsaved changes)' : ''}. It only advises: you still approve each application.
        Nothing is saved, and each check uses a little Claude credit.
      </p>

      <div className="bot-photo-inputs">
        <div>
          <div className="field-label">Store photos (up to {maxPhotos})</div>
          <div className="bot-thumbs">
            {photos.map((p, i) => (
              <Thumb key={i} file={p} onRemove={() => { setPhotos(photos.filter((_, j) => j !== i)); setResult(null); }} />
            ))}
            {photos.length < maxPhotos && (
              <label className="bot-add">
                <input type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={addPhotos} hidden />
                + Add photo
              </label>
            )}
          </div>
          <span className="field-hint">Best: the storefront from across the street, and the inside showing the shelves.</span>
        </div>
        <div>
          <div className="field-label">Business permit (optional)</div>
          <div className="bot-thumbs">
            {permit ? <Thumb file={permit} onRemove={() => { setPermit(null); setResult(null); }} /> : (
              <label className="bot-add">
                <input type="file" accept="image/jpeg,image/png,image/webp" onChange={addPermit} hidden />
                + Add permit
              </label>
            )}
          </div>
          <span className="field-hint">A photo of the permit. An expired one is fine.</span>
        </div>
      </div>

      {error && <div className="field-error bot-photo-error">{error}</div>}
      <div className="form-actions">
        {busy && <span className="muted">Checking… this can take up to a minute.</span>}
        <button className="btn btn-primary" onClick={check} disabled={busy || photos.length === 0}>Check photos</button>
      </div>

      {result && <CheckResult r={result} />}
    </Panel>
  );
}

export function Thumb({ file, onRemove }) {
  return (
    <div className="bot-thumb">
      <img src={file.preview} alt={file.name} />
      <button type="button" onClick={onRemove} aria-label={`Remove ${file.name}`}>×</button>
    </div>
  );
}

export function CheckResult({ r }) {
  const [tone, label] = CONFIDENCE[r.confidence] || CONFIDENCE.low;
  const p = r.permit;
  return (
    <div className="bot-result">
      <div className="bot-result-head">
        <span className="bot-result-type">{r.store_type_label}</span>
        <Badge tone={tone}>{label}</Badge>
        {r.needs_review ? <Badge tone="warning">Look at this one yourself</Badge> : <Badge tone="ok">No problems found</Badge>}
      </div>
      {r.summary && <p className="bot-result-summary">{r.summary}</p>}
      <dl className="bot-result-list">
        <dt>Why</dt><dd>{r.reason || '-'}</dd>
        <dt>Kit to send</dt><dd>{r.kit || <span className="muted">Not filled in for this store type yet</span>}</dd>
        {r.photo_concerns.length > 0 && (<><dt>Photo problems</dt><dd><ul>{r.photo_concerns.map((c, i) => <li key={i}>{c}</li>)}</ul></dd></>)}
      </dl>

      <div className="bot-result-sub">Permit</div>
      {!r.permit_sent && <p className="muted">No permit was uploaded.</p>}
      {r.permit_sent && !p && <p className="muted">Claude gave no permit details.</p>}
      {p && (
        <dl className="bot-result-list">
          <dt>Document</dt><dd>{p.document_type || '-'}{!p.readable && <> <Badge tone="danger">Hard to read</Badge></>}</dd>
          <dt>Business name</dt><dd>{p.business_name || '-'}</dd>
          <dt>Owner</dt><dd>{p.owner_name || '-'}</dd>
          <dt>Address</dt><dd>{p.address || '-'}</dd>
          <dt>Valid until / year</dt>
          <dd>{p.valid_until_or_year || '-'} {p.expired === true && <Badge tone="warning">Expired (allowed)</Badge>}{p.expired === false && <Badge tone="ok">Still valid</Badge>}</dd>
          <dt>Issued by</dt><dd>{p.issued_by || '-'}</dd>
          {p.concerns.length > 0 && (<><dt>Permit problems</dt><dd><ul>{p.concerns.map((c, i) => <li key={i}>{c}</li>)}</ul></dd></>)}
        </dl>
      )}
    </div>
  );
}
