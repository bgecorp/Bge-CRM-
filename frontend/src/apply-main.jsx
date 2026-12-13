// The application form on its own, without the CRM around it (apply.html).
import { createRoot } from 'react-dom/client';
import ApplyForm from './pages/ApplyForm.jsx';

const token = window.location.pathname.replace(/^\/apply\//, '').replace(/\/+$/, '');
createRoot(document.getElementById('root')).render(<ApplyForm token={token} />);
