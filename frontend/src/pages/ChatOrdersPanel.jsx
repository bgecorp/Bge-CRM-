import { useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api.js';
import { Panel, useApi } from '../components.jsx';
import { money } from '../format.js';

const whole = (value, max) => {
  const n = Number(value);
  return Number.isInteger(n) && n >= 1 && n <= max ? n : null;
};

// The same keys and names as ChatOrders::PAYMENTS on the server.
const WAYS = [['cod', 'COD (cash on delivery)'], ['gcash', 'GCash'], ['qrph', 'QR Ph'], ['card', 'Credit card'], ['shopeepay', 'ShopeePay'], ['spaylater', 'SPayLater']];

/** The owner's switch that lets the bot take orders in the chat, with the price and minimum it uses. */
export default function ChatOrdersPanel() {
  const { data, reload } = useApi(() => api.get('/settings'), []);
  const [form, setForm] = useState(null);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  if (!data) return null;
  const values = form ?? {
    on: !!data.messenger_orders,
    price: String(data.messenger_order_pack_price),
    min: String(data.messenger_order_min_packs),
    ways: data.messenger_order_payments,
    buttons: !!data.messenger_order_buttons,
  };
  const change = (patch) => {
    setSaved(false);
    setError('');
    setForm({ ...values, ...patch });
  };
  const price = whole(values.price, 10000);
  const min = whole(values.min, 1000);

  async function submit(e) {
    e.preventDefault();
    if (!price || !min) {
      setError('The price must be a whole number from 1 to 10,000, and the minimum from 1 to 1,000 packs.');
      return;
    }
    if (!values.ways.length) {
      setError('Tick at least one way to pay.');
      return;
    }
    setBusy(true);
    try {
      await api.put('/settings', { messenger_orders: values.on, messenger_order_pack_price: price, messenger_order_min_packs: min, messenger_order_payments: values.ways, messenger_order_buttons: values.buttons });
      setForm(null);
      setSaved(true);
      reload();
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Panel title="Orders in the chat">
      <form onSubmit={submit} className="follow-ups">
        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={values.on} onChange={(e) => change({ on: e.target.checked })} /> Let the bot take orders</span>
          <span className="field-hint">
            The bot asks how many packs, checks the delivery address and how the customer will pay, then puts the order on the Web Orders page as New.
            The customer gets an order summary right away. Your team still confirms and ships it. While this is off, the bot only leaves a note for your team, except in a test chat, where you can try it.
          </span>
        </label>

        <div className="follow-ups-step">
          <span>Price per pack ₱</span>
          <input type="number" min="1" max="10000" value={values.price} onChange={(e) => change({ price: e.target.value })} aria-label="Price per pack in pesos" />
          <span>Minimum order</span>
          <input type="number" min="1" max="1000" value={values.min} onChange={(e) => change({ min: e.target.value })} aria-label="Minimum packs in one order" />
          <span>packs{price && min ? ` (${money(price * min)})` : ''}</span>
        </div>

        <div className="follow-ups-step">
          <span>Ways to pay</span>
          {WAYS.map(([key, name]) => (
            <label key={key} style={{ display: 'inline-flex', alignItems: 'center', gap: 6, marginRight: 8 }}>
              <input type="checkbox" style={{ width: 'auto' }} checked={values.ways.includes(key)}
                onChange={(e) => change({ ways: WAYS.map(([k]) => k).filter((k) => (k === key ? e.target.checked : values.ways.includes(k))) })} />
              {name}
            </label>
          ))}
        </div>

        <label className="field checkbox follow-ups-switch">
          <span><input type="checkbox" checked={values.buttons} onChange={(e) => change({ buttons: e.target.checked })} /> Send tap buttons in Messenger</span>
          <span className="field-hint">
            When the bot asks how many packs, the customer gets three buttons to tap: {min ? `${min}, ${min * 2} and ${min * 3}` : 'three numbers of'} packs, each with its total.
            When it asks about the saved address, they get “Tama ang address” and “Iba ang address”. They can still type their answer.
            Text messages (SMS) cannot carry buttons. While this is off, you can still try the buttons in a test chat.
          </span>
        </label>

        <p className="muted small">
          Every order in the chat uses this price, minimum and ways to pay. If you change them, change them in the bot’s instructions above too, so the bot says the same when a customer only asks.
          See the orders in <Link to="/web-orders">Web Orders</Link>.
        </p>

        <div className="form-actions">
          {error && <span className="field-error">{error}</span>}
          {saved && <span className="muted">Saved. {data.messenger_orders ? 'The bot takes orders in the chat.' : 'The bot does not take orders; it leaves a note for your team.'}</span>}
          <button className="btn btn-primary" disabled={!form || busy}>Save</button>
        </div>
      </form>
    </Panel>
  );
}
