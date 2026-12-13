import { fileURLToPath } from 'node:url'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

const page = (name) => fileURLToPath(new URL(`./${name}.html`, import.meta.url))

// On this computer, /apply/<code> opens the form's own page, the way .htaccess does on the live site.
const toApplyPage = (req, _res, next) => {
  if (/^\/apply\/[A-Za-z0-9]+\/?(\?.*)?$/.test(req.url)) req.url = '/apply.html'
  next()
}
const applyPage = {
  name: 'apply-page',
  configureServer: (server) => { server.middlewares.use(toApplyPage) },
  configurePreviewServer: (server) => { server.middlewares.use(toApplyPage) },
}

// https://vite.dev/config/
export default defineConfig({
  plugins: [react(), applyPage],
  build: {
    rollupOptions: {
      // Two pages: the CRM, and the customer's application form on its own so it opens fast on a phone.
      input: { main: page('index'), apply: page('apply') },
    },
  },
})
