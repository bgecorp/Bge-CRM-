import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import './index.css';
import App from './App.jsx';
import { PageError } from './components.jsx';
import { startResponsiveTables } from './responsiveTables.js';

startResponsiveTables();

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <BrowserRouter>
      <PageError>
        <App />
      </PageError>
    </BrowserRouter>
  </StrictMode>,
);
