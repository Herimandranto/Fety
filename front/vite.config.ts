import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// Dev: the API is proxied, so the browser sees ONE origin (localhost:5173).
// The refresh-token cookie (path /api/auth, SameSite=Lax) then works without CORS.
// Prod: same idea with a Vercel rewrite /api/* -> API (see vercel.json).
export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/api': { target: process.env.API_URL ?? 'http://localhost:8000', changeOrigin: true },
    },
  },
})
