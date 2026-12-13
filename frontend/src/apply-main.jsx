/** @jsxImportSource preact */
// The application form on its own, without the CRM around it (apply.html).
import { render } from 'preact';
import ApplyForm from './pages/ApplyForm.jsx';

const token = window.location.pathname.replace(/^\/apply\//, '').replace(/\/+$/, '');
const root = document.getElementById('root');
root.textContent = ''; // the "Binubuksan ang form…" placeholder
render(<ApplyForm token={token} />, root);
