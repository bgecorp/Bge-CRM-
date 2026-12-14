/** @jsxImportSource preact */
// This page is built with Preact, not the CRM's React: the same way of writing, in a program about
// a tenth of the size, so the whole form fits inside its one HTML file (see vite.config.js) and
// shows as soon as that file arrives. Nothing here may import from the CRM's own files.
import { useEffect, useRef, useState } from 'preact/hooks';
import { PROVINCES } from '../phProvinces.js';
import '../apply.css';

// Same rule as api.js: the live site sets VITE_API_URL (/api); on this computer it is the local server.
const API_BASE = import.meta.env.VITE_API_URL || `http://${window.location.hostname || '127.0.0.1'}:8000/api`;

// The CRM's four store types (the same values the server accepts).
const STORE_TYPES = [['small_sari_sari', 'Small Sari-Sari'], ['regular_sari_sari', 'Regular Sari-Sari'], ['mini_grocery', 'Mini-Grocery'], ['regular_grocery', 'Regular Grocery']];

// Who the customer is. They say so in Messenger by tapping a button; the form's link then carries it as "?as=...".
// A link without it (an older button) opens the store form with all four store types.
const ALL_TYPES = STORE_TYPES.map(([value]) => value);
const KINDS = {
  sari_sari: { title: 'Free Packs Application Form', types: ['small_sari_sari', 'regular_sari_sari'] },
  grocery: { title: 'Free Packs Application Form', types: ['mini_grocery', 'regular_grocery'] },
  agent: { title: 'Distributor Agent Form', types: [] },
};
const STORE = { title: 'Free Packs Application Form', types: ALL_TYPES };
const asked = () => {
  const as = new URLSearchParams(window.location.search).get('as');
  return KINDS[as] ? as : null;
};

const PHONE_HELP = 'Ilagay po ang tamang cellphone number: 11 numero na nagsisimula sa 09 (halimbawa 09171234567).';
const EMPTY = { store_name: '', store_type: '', owner_name: '', phone: '', province: '', city: '', barangay: '', house: '', street: '', landmark: '', company: '', area: '' };

/** A Philippine mobile number as 09XXXXXXXXX, or null. Same rule as the server. */
export function mobile(typed) {
  const value = typed.trim();
  if (!/^\+?[0-9 ()\-.]+$/.test(value)) return null;
  let digits = value.replace(/[^0-9]/g, '');
  if (value.startsWith('+') && !digits.startsWith('63')) return null;
  if (digits.length === 12 && digits.startsWith('639')) digits = `0${digits.slice(2)}`;
  return /^09[0-9]{9}$/.test(digits) ? digits : null;
}

async function call(path, body) {
  const res = await fetch(API_BASE + path, {
    method: body ? 'POST' : 'GET',
    headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    // 413 = the server found the form too large, which can only be the pictures.
    const message = res.status === 413 ? 'Masyado pong malaki ang mga picture. Pakipalitan ng ibang picture at subukan ulit.' : data.message;
    throw Object.assign(new Error(message || 'May problema po sa koneksyon. Pakisubukan ulit.'), { status: res.status, errors: data.errors || {} });
  }
  return data;
}

/** What each box still needs, in the customer's words. Empty object = ready to send. */
// A phone's photo is several megabytes. It is made smaller here, on the phone, so sending the form stays quick.
// The live server takes about 1 MB for the whole form (measured: 900 KB goes through, 1.2 MB is refused),
// so each picture is kept under about 260 KB: smaller and more compressed, step by step, until it fits.
const PICTURE_CHARS = 350000; // the picture as it is sent (base64 text)
const PICTURE_STEPS = [[1600, 0.75], [1600, 0.6], [1400, 0.6], [1200, 0.6], [1200, 0.45], [1000, 0.45], [800, 0.4], [640, 0.35]];
function shrink(file) {
  return new Promise((resolve, reject) => {
    const address = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      const canvas = document.createElement('canvas');
      const ctx = canvas.getContext('2d');
      let url = '';
      for (const [side, quality] of PICTURE_STEPS) {
        const scale = Math.min(1, side / Math.max(img.naturalWidth, img.naturalHeight));
        canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
        canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        url = canvas.toDataURL('image/jpeg', quality);
        if (url.length <= PICTURE_CHARS) break;
      }
      URL.revokeObjectURL(address);
      resolve({ url, media_type: 'image/jpeg', data: url.slice(url.indexOf(',') + 1) });
    };
    img.onerror = () => { URL.revokeObjectURL(address); reject(new Error('unreadable')); };
    img.src = address;
  });
}

// One picture to upload: two buttons (the phone's camera, or a picture already on the phone), then the picture itself.
function PictureField({ label, hint, value, had, error, busy, onPick, onRemove }) {
  return (
    <div className={`af-field af-pic ${error ? 'bad' : ''}`}>
      <span className="af-label">{label}</span>
      {value ? (
        <div className="af-pic-chosen">
          <img src={value.url} alt="" />
          <div>
            <strong className="af-pic-ok">✓ Napili na</strong>
            <button type="button" className="af-pic-change" onClick={onRemove}>Palitan</button>
          </div>
        </div>
      ) : (
        <div className="af-pic-buttons">
          {/* Sent with the form an earlier time: it is kept unless they pick another. */}
          {had && <span className="af-pic-had">✓ May na-upload na po kayo. Pumili lang ulit kung papalitan.</span>}
          {/* One button: the phone's own chooser already offers the camera, the gallery and files. */}
          <label className="af-pic-btn">
            <input type="file" accept="image/*" onChange={onPick} disabled={busy} />
            <span aria-hidden="true">📷</span> Upload / Take Picture
          </label>
        </div>
      )}
      {busy ? <span className="af-hint">Inihahanda ang picture…</span>
        : error ? <span className="af-error" role="alert">{error}</span>
          : hint && <span className="af-hint">{hint}</span>}
    </div>
  );
}

function check(form, kind, pictures, had) {
  const e = {};
  if (!/^\S+(\s+\S+)+$/.test(form.owner_name.trim())) e.owner_name = 'Ilagay po ang buong pangalan (pangalan at apelyido).';
  if (!mobile(form.phone)) e.phone = PHONE_HELP;
  if (kind === 'agent') {
    if (form.company.trim().length < 2) e.company = 'Ilagay po ang pangalan ng company ninyo.';
    if (form.area.trim().length < 3) e.area = 'Ilagay po ang lugar na sakop ninyo.';
    return e;
  }
  if (form.store_name.trim().length < 2) e.store_name = 'Ilagay po ang pangalan ng tindahan.';
  if (!form.store_type) e.store_type = 'Pumili po ng klase ng tindahan.';
  if (!form.province) e.province = 'Pumili po ng probinsya.';
  if (!form.city) e.city = 'Pumili po ng city o municipality.';
  if (!form.barangay) e.barangay = 'Pumili po ng barangay.';
  if (!form.house.trim()) e.house = 'Ilagay po ang unit, house o lot number, o ang building, subdivision o purok.';
  if (form.landmark.trim().length < 3) e.landmark = 'Ilagay po ang landmark na malapit sa tindahan.';
  if (!pictures.store_photo && !had.store_photo) e.store_photo = 'Mag-upload po ng picture ng tindahan.';
  return e;
}

export default function ApplyForm({ token }) {
  // The form shows at once. What the server knows about it (filled in before? closed?) arrives a moment later.
  const [info, setInfo] = useState({ open: true, submitted: false });
  // Who the customer is: from the button they tapped in Messenger, else what the server remembers.
  const [kind, setKind] = useState(asked);
  const shown = KINDS[kind] || STORE;
  const [problem, setProblem] = useState('');
  const touched = useRef(false);
  const [form, setForm] = useState(EMPTY);
  const [pictures, setPictures] = useState({ store_photo: null, permit: null });
  const [preparing, setPreparing] = useState(''); // which picture is being made smaller
  const [cities, setCities] = useState(null); // null = not loaded for the chosen province
  const [errors, setErrors] = useState({});
  const [sending, setSending] = useState(false);
  const [failed, setFailed] = useState('');
  const [done, setDone] = useState(false);
  const top = useRef(null);

  useEffect(() => { document.title = `LongLife ${shown.title}`; }, [shown]);

  useEffect(() => {
    // apply.html already asked the server while this script was loading; use that answer if it is there.
    const early = window.__applyInfo;
    window.__applyInfo = undefined;
    const fresh = () => call(`/apply/${token}`);
    // (Not named "asked": that is the function above that reads the link, and it is used just below.)
    const answer = early
      ? early.then((r) => {
        if (r.status === 404 && r.data) throw Object.assign(new Error('not found'), { status: 404 });
        // Anything that is not a clear answer (weak signal, an error page) is simply asked again.
        return r.ok && r.data && typeof r.data.open === 'boolean' ? r.data : fresh();
      }, fresh)
      : fresh();
    answer
      .then((d) => {
        setInfo(d);
        // Earlier answers are put back only if the customer has not started typing.
        // (When they tapped a different kind's button this time, the old answers are for another form.)
        const sameKind = !asked() || !d.customer_type || asked() === d.customer_type || (asked() !== 'agent' && d.customer_type !== 'agent');
        if (d.filled && !touched.current && sameKind) {
          const filled = { ...EMPTY, ...d.filled };
          if (asked() && asked() !== 'agent' && !KINDS[asked()].types.includes(filled.store_type)) filled.store_type = '';
          setForm(filled);
        }
        setKind((k) => k || (KINDS[d.customer_type] ? d.customer_type : null));
      })
      // A link that does not exist says so. A weak signal does not block the form: sending it will show any problem.
      .catch((e) => { if (e.status === 404) setProblem('Hindi po mabuksan ang form na ito. Pakibuksan ulit mula sa button sa Messenger.'); });
  }, [token]);

  // The cities and barangays of the chosen province.
  useEffect(() => {
    if (!form.province) { setCities(null); return undefined; }
    let current = true;
    setCities(null);
    call(`/apply/places/${form.province}`)
      .then((d) => { if (current) setCities(d.cities); })
      .catch(() => { if (current) setFailed('Hindi po na-load ang listahan ng lugar. Pakisubukan ulit.'); });
    return () => { current = false; };
  }, [form.province]);

  const set = (key) => (e) => {
    const value = e.target.value;
    touched.current = true;
    setForm((f) => ({
      ...f,
      [key]: value,
      // A new province or city empties what was picked under the old one.
      ...(key === 'province' ? { city: '', barangay: '' } : {}),
      ...(key === 'city' ? { barangay: '' } : {}),
    }));
    setErrors((old) => ({ ...old, [key]: undefined }));
    setFailed('');
  };

  async function submit(e) {
    e.preventDefault();
    const found = check(form, kind, pictures, info.pictures || {});
    setErrors(found);
    if (Object.keys(found).length > 0) {
      setFailed('May kulang o mali pa po. Pakitingnan ang mga naka-pula.');
      document.querySelector('.af-field.bad')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    setSending(true);
    setFailed('');
    try {
      await call(`/apply/${token}`, kind === 'agent'
        ? { customer_type: 'agent', owner_name: form.owner_name, company: form.company, phone: form.phone, area: form.area }
        : { ...form, customer_type: kind, ...Object.fromEntries(Object.entries(pictures).filter(([, p]) => p).map(([k, p]) => [k, { media_type: p.media_type, data: p.data }])) });
      setDone(true);
      top.current?.scrollIntoView();
    } catch (err) {
      const fromServer = Object.fromEntries(Object.entries(err.errors || {}).map(([k, v]) => [k, v[0]]));
      setErrors(fromServer);
      setFailed(Object.keys(fromServer).length > 0 ? 'May kulang o mali pa po. Pakitingnan ang mga naka-pula.' : err.message);
    } finally {
      setSending(false);
    }
  }

  const barangays = cities?.find((c) => c.name === form.city)?.barangays || [];
  const pick = (key) => async (e) => {
    const file = e.target.files && e.target.files[0];
    e.target.value = ''; // so the same picture can be picked again after "Palitan"
    if (!file) return;
    touched.current = true;
    setPreparing(key);
    try {
      const picture = await shrink(file);
      setPictures((old) => ({ ...old, [key]: picture }));
      setErrors((old) => ({ ...old, [key]: undefined }));
      setFailed('');
    } catch {
      setErrors((old) => ({ ...old, [key]: 'Hindi po mabasa ang picture na ito. Pakisubukan ang iba.' }));
    } finally {
      setPreparing('');
    }
  };
  const picture = (key, label, hint) => (
    <PictureField
      label={label} hint={hint} value={pictures[key]} had={Boolean(info.pictures && info.pictures[key])} error={errors[key]} busy={preparing === key}
      onPick={pick(key)} onRemove={() => setPictures((old) => ({ ...old, [key]: null }))}
    />
  );
  const field = (key, label, input, hint) => (
    <label className={`af-field ${errors[key] ? 'bad' : ''}`}>
      <span className="af-label">{label}</span>
      {input}
      {errors[key] ? <span className="af-error" role="alert">{errors[key]}</span> : hint && <span className="af-hint">{hint}</span>}
    </label>
  );

  let body;
  if (problem) {
    body = <p className="af-message">{problem}</p>;
  } else if (done) {
    body = (
      <div className="af-done">
        <div className="af-check" aria-hidden="true">✓</div>
        <h2>Salamat po!</h2>
        {kind === 'agent' ? (
          <>
            <p>Natanggap na namin ang detalye ninyo.</p>
            <p>Pwede n’yo na pong isara ang page na ito at bumalik sa Messenger.</p>
          </>
        ) : (
          <>
            <p>Natanggap na namin ang application ninyo.</p>
            {/* The form insists on the store picture; the permit is the one that can still be missing. */}
            {/* "i‑me‑message" is written with hyphens that do not break, so a phone keeps the word in one piece. */}
            {pictures.permit || (info.pictures && info.pictures.permit) ? (
              <>
                <p>Titingnan po ito ng team namin sa loob ng isang araw. Kapag approved na, i‑me‑message namin kayo sa Messenger para sa padala ng free packs ninyo.</p>
                <p>Pwede n’yo na pong isara ang page na ito.</p>
              </>
            ) : (
              <>
                <p>Konti na lang po! I-send lang sa Messenger ang picture ng business permit ninyo (pwede po ang expired), hindi n’yo na kailangang sagutan ulit ang form.</p>
                <p>Titingnan po ng team namin ang application sa loob ng isang araw. Kapag approved na, i‑me‑message namin kayo sa Messenger para sa padala ng free packs ninyo.</p>
              </>
            )}
          </>
        )}
      </div>
    );
  } else if (!info.open) {
    body = <p className="af-message">Na-review na po ng team ang application na ito. I-message po kami sa Messenger kung may babaguhin.</p>;
  } else if (kind === 'agent') {
    body = (
      <form onSubmit={submit} noValidate>
        {info.submitted && info.customer_type === 'agent' && <p className="af-note">Nasagutan n’yo na po ito. Pwede n’yong baguhin ang detalye at i-submit ulit.</p>}

        {field('owner_name', 'Buong Pangalan', <input value={form.owner_name} onInput={set('owner_name')} maxLength={120} autoComplete="name" />, 'Pangalan at apelyido')}
        {field('company', 'Pangalan ng Company', <input value={form.company} onInput={set('company')} maxLength={120} autoComplete="organization" />, 'Ang distributor company na kinabibilangan ninyo')}
        {field('phone', 'Contact Number', (
          <input value={form.phone} onInput={set('phone')} maxLength={20} inputMode="tel" autoComplete="tel" placeholder="09XXXXXXXXX" />
        ), '11 numero, nagsisimula sa 09')}
        {field('area', 'Lugar na Sakop', <input value={form.area} onInput={set('area')} maxLength={200} />, 'Halimbawa: Quezon City at Caloocan')}

        {failed && <div className="af-failed" role="alert">{failed}</div>}
        <button className="af-submit" type="submit" disabled={sending}>{sending ? 'Sine-send…' : 'I-submit ang Form'}</button>
        <p className="af-privacy">Gagamitin lang po namin ang detalyeng ito para makausap kayo. <a href="/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a></p>
      </form>
    );
  } else {
    body = (
      <form onSubmit={submit} noValidate>
        {info.submitted && info.customer_type !== 'agent' && <p className="af-note">Nasagutan n’yo na po ito. Pwede n’yong baguhin ang detalye at i-submit ulit.</p>}

        {field('store_name', 'Pangalan ng Tindahan', <input value={form.store_name} onInput={set('store_name')} maxLength={120} autoComplete="organization" />)}
        {field('store_type', 'Klase ng Tindahan', (
          <select value={form.store_type} onChange={set('store_type')}>
            <option value="">Pumili</option>
            {STORE_TYPES.filter(([value]) => shown.types.includes(value)).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        ))}
        {field('owner_name', 'Buong Pangalan', <input value={form.owner_name} onInput={set('owner_name')} maxLength={120} autoComplete="name" />, 'Pangalan at apelyido')}
        {field('phone', 'Contact Number', (
          <input value={form.phone} onInput={set('phone')} maxLength={20} inputMode="tel" autoComplete="tel" placeholder="09XXXXXXXXX" />
        ), '11 numero, nagsisimula sa 09')}

        <h2 className="af-section">Address ng Tindahan</h2>
        {/* As an address is written: house and street first, then the place (province before city before barangay, because each list depends on the one above it), and the landmark last. */}
        {field('house', 'Unit / House / Lot Number & Building / Subdivision / Purok', <input value={form.house} onInput={set('house')} maxLength={100} autoComplete="address-line1" />, 'Halimbawa: Lot 5 Blk 2 Villa Rosa Subd., o Purok 3')}
        {field('street', 'Street Name', <input value={form.street} onInput={set('street')} maxLength={100} autoComplete="address-line2" />, 'Halimbawa: Mabini St. Kung walang pangalan ang kalye, iwanang blangko.')}
        {field('province', 'Probinsya', (
          <select value={form.province} onChange={set('province')}>
            <option value="">Pumili</option>
            {PROVINCES.map(([code, name]) => <option key={code} value={code}>{name}</option>)}
          </select>
        ))}
        {field('city', 'City / Municipality', (
          <select value={form.city} onChange={set('city')} disabled={!cities}>
            <option value="">{!form.province ? 'Pumili muna ng probinsya' : cities ? 'Pumili' : 'Nilo-load…'}</option>
            {(cities || []).map((c) => <option key={c.name} value={c.name}>{c.name}</option>)}
          </select>
        ))}
        {field('barangay', 'Barangay', (
          <select value={form.barangay} onChange={set('barangay')} disabled={!form.city}>
            <option value="">{form.city ? 'Pumili' : 'Pumili muna ng city o municipality'}</option>
            {barangays.map((b) => <option key={b} value={b}>{b}</option>)}
          </select>
        ))}
        {field('landmark', 'Landmark', <input value={form.landmark} onInput={set('landmark')} maxLength={200} />, 'Halimbawa: tapat ng chapel, katabi ng basketball court')}

        <h2 className="af-section">Picture ng Tindahan at Permit</h2>
        {picture('store_photo', 'Upload Store Picture', 'Kuha mula sa labas, kita ang buong tindahan.')}
        {picture('permit', 'Upload Business Permit', 'Pwede po ang expired na permit.')}

        {failed && <div className="af-failed" role="alert">{failed}</div>}
        <button className="af-submit" type="submit" disabled={sending}>{sending ? 'Sine-send…' : 'I-submit ang Form'}</button>
        {sending && (pictures.store_photo || pictures.permit) && <p className="af-privacy">Ina-upload po ang mga picture. Sandali lang po, huwag isara ang page.</p>}
        <p className="af-privacy">Gagamitin lang po namin ang detalyeng ito para sa application ninyo. <a href="/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a></p>
      </form>
    );
  }

  return (
    <div className="af-page" ref={top}>
      <main className="af-card">
        <header className="af-head">
          <img src="/longlife-logo.webp" alt="LongLife" width="480" height="112" />
          <h1>{shown.title}</h1>
        </header>
        {body}
      </main>
    </div>
  );
}
