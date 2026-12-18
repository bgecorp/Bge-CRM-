import { useState } from 'react';
import { Link } from 'react-router-dom';
import { MessageSquare, Phone } from 'lucide-react';
import { api, qs } from '../api.js';
import { ConfirmDelete, Empty, Field, Loading, Modal, OrderNo, PageHeader, Panel, useApi } from '../components.jsx';
import { money } from '../format.js';

export const WEB_ORDER_STATUS = {
  new: { label: 'New', tone: 'danger' },
  confirmed: { label: 'Confirmed', tone: 'warning' },
  shipped: { label: 'Shipped', tone: 'neutral' },
  delivered: { label: 'Delivered', tone: 'ok' },
  cancelled: { label: 'Cancelled', tone: 'neutral' },
};

// How the customer said they will pay. Orders from the website are always cash on delivery.
const PAYMENT = { cod: 'Cash on delivery', gcash: 'GCash', qrph: 'QR Ph', card: 'Credit card', shopeepay: 'ShopeePay', spaylater: 'SPayLater', other: 'Other: ask the customer' };

function when(value) {
  return new Date(value).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/** Orders customers placed on the public landing page, and the ones the bot took in Messenger. */
export default function WebOrders() {
  const [status, setStatus] = useState('new');
  const [search, setSearch] = useState('');
  // A search looks through every status, so an order number always turns up.
  const params = qs(search.trim() ? { search: search.trim() } : { status });
  const { data, error, loading, reload } = useApi(() => api.get('/web-orders' + params), [params]);
  const [editing, setEditing] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const counts = data?.counts || {};
  const all = Object.values(counts).reduce((a, b) => a + Number(b), 0);

  return (
    <>
      <PageHeader title="Web orders" subtitle="Orders from your website and from the Messenger bot" />

      <div className="toolbar">
        <div className="tabs">
          {Object.entries(WEB_ORDER_STATUS).map(([key, s]) => (
            <button key={key} className={status === key && !search.trim() ? 'tab active' : 'tab'} onClick={() => { setStatus(key); setSearch(''); }}>
              {s.label} <span className="tab-count">{counts[key] || 0}</span>
            </button>
          ))}
          <button className={status === '' && !search.trim() ? 'tab active' : 'tab'} onClick={() => { setStatus(''); setSearch(''); }}>All <span className="tab-count">{all}</span></button>
        </div>
        <input className="search" type="search" placeholder="Search order number, name or phone" value={search} onChange={(e) => setSearch(e.target.value)} />
      </div>

      <Panel flush>
        <p className="notice">Confirm each new order with the customer (call, text, or their chat), then move it along: Confirmed → Shipped → Delivered.</p>
        <Loading error={error} loading={loading && !data} />
        {data && data.orders.length === 0 && <Empty>No orders here yet.</Empty>}
        {data && data.orders.length > 0 && (
          <table className="table">
            <thead>
              <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Products</th>
                <th className="num">Total</th>
                <th>Deliver to</th>
                <th>Status</th>
                <th aria-label="Actions" />
              </tr>
            </thead>
            <tbody>
              {data.orders.map((o) => (
                <tr key={o.order_number}>
                  <td>
                    <OrderNo value={o.order_number} />
                    <div className="muted small">{when(o.created_at)}</div>
                    {o.source !== 'website' && (
                      <div className="small">
                        {o.source === 'test_chat' ? 'Test chat, not a real order' : o.source === 'sms' ? 'From a text (SMS)' : 'From Messenger'}
                        {o.messenger_conversation_id && <> · <Link to={`/conversations?open=${o.messenger_conversation_id}`}>Open chat</Link></>}
                      </div>
                    )}
                  </td>
                  <td className="keep">
                    {o.customer_name}
                    <div className="small">
                      <a href={`tel:${o.phone.replace(/[^0-9+]/g, '')}`}><Phone size={13} /> {o.phone}</a>{' '}
                      <a href={`sms:${o.phone.replace(/[^0-9+]/g, '')}`} aria-label="Text"><MessageSquare size={13} /></a>
                    </div>
                  </td>
                  <td>
                    {o.items.map((i) => (
                      <div key={i.offer}>{i.quantity} × {i.name}{i.deal ? <span className="muted small"> ({i.deal})</span> : ''}</div>
                    ))}
                  </td>
                  <td className="num">
                    {money(o.total)}
                    <div className="muted small">{PAYMENT[o.payment_method] || o.payment_method}</div>
                    {o.price_to_confirm && <div className="muted small">+ price to confirm</div>}
                  </td>
                  <td>
                    {o.address}
                    {o.city && !o.address.includes(o.city) && <div className="muted small">{o.city}</div>}
                    {o.notes && <div className="muted small">“{o.notes}”</div>}
                  </td>
                  <td className="keep">
                    <span className={`tag tag-${WEB_ORDER_STATUS[o.status]?.tone}`}>{WEB_ORDER_STATUS[o.status]?.label}</span>
                    {o.admin_notes && <div className="muted small">{o.admin_notes}</div>}
                    {o.handler && <div className="muted small">by {o.handler.name}</div>}
                  </td>
                  <td className="right">
                    <button className="btn btn-small" onClick={() => setEditing(o)}>Update</button>{' '}
                    <button className="btn btn-ghost btn-small" onClick={() => setDeleting(o)}>Delete</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Panel>

      {editing && <StatusForm order={editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
      {deleting && (
        <ConfirmDelete
          title="Delete web order"
          message={`Delete order ${deleting.order_number} from ${deleting.customer_name}? Use this for spam or test orders; cancel real ones instead.`}
          onClose={() => setDeleting(null)}
          onConfirm={async () => { await api.del(`/web-orders/${deleting.order_number}`); setDeleting(null); reload(); }}
        />
      )}
    </>
  );
}

function StatusForm({ order, onClose, onSaved }) {
  const [form, setForm] = useState({ status: order.status, admin_notes: order.admin_notes || '' });
  const [error, setError] = useState('');

  async function submit(e) {
    e.preventDefault();
    try {
      await api.put(`/web-orders/${order.order_number}`, form);
      onSaved();
    } catch (err) {
      setError(err.message);
    }
  }

  return (
    <Modal title={`Order ${order.order_number}: ${order.customer_name}`} onClose={onClose}>
      <form onSubmit={submit} className="form-grid">
        <Field label="Status">
          <select value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
            {Object.entries(WEB_ORDER_STATUS).map(([k, s]) => <option key={k} value={k}>{s.label}</option>)}
          </select>
        </Field>
        <Field label="Notes for the team" hint="e.g. Called, ships Friday via J&T">
          <input value={form.admin_notes} onChange={(e) => setForm({ ...form, admin_notes: e.target.value })} />
        </Field>
        {error && <div className="alert alert-error span-2">{error}</div>}
        <div className="form-actions span-2">
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button type="submit" className="btn btn-primary">Save</button>
        </div>
      </form>
    </Modal>
  );
}
