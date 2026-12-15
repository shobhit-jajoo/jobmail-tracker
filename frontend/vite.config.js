import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
// /api is proxied to the PHP server, so the app and the API share one origin in dev, like in production
// (Vercel rewrites /api to Render). That keeps the HttpOnly refresh cookie first-party.
export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': { target: process.env.API_PROXY_TARGET || 'http://localhost:8000', xfwd: true },
    },
  },
})
