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

// The form's page carries its own program and styles inside the one HTML file, so a phone needs a
// single download before the form shows (the CRM's files stay separate).
const inlineApplyPage = {
  name: 'inline-apply-page',
  apply: 'build',
  enforce: 'post',
  generateBundle(_options, bundle) {
    const html = bundle['apply.html']
    if (!html) return
    let source = String(html.source)
    source = source.replace(/<script type="module"[^>]*\ssrc="\/(assets\/[^"]+\.js)"[^>]*><\/script>/g, (tag, file) => {
      const chunk = bundle[file]
      // Only a program that stands alone can be put inside the page.
      if (!chunk || chunk.type !== 'chunk' || chunk.imports.length > 0 || chunk.dynamicImports.length > 0) return tag
      delete bundle[file]
      return `<script type="module">${chunk.code.replace(/<\/script/gi, '<\\/script')}</script>`
    })
    source = source.replace(/<link rel="stylesheet"[^>]*\shref="\/(assets\/[^"]+\.css)"[^>]*>/g, (tag, file) => {
      const css = bundle[file]
      if (!css || css.type !== 'asset') return tag
      delete bundle[file]
      return `<style>${String(css.source).replace(/<\/style/gi, '<\\/style')}</style>`
    })
    html.source = source
  },
}

// https://vite.dev/config/
export default defineConfig({
  plugins: [react(), applyPage, inlineApplyPage],
  build: {
    // No shared "preload helper" file: with it the form's program could not stand alone inside its page.
    // (It only helps very old browsers fetch files early; pages work the same without it.)
    modulePreload: { polyfill: false },
    rollupOptions: {
      // Two pages: the CRM, and the customer's application form on its own so it opens fast on a phone.
      input: { main: page('index'), apply: page('apply') },
    },
  },
})
