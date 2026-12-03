import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// In development the browser calls /api/... on the Vite server, which forwards it to the PHP
// backend. Same origin = no CORS setup needed while developing.
export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://localhost:8083', // PHP API gateway (docker container)
        changeOrigin: true,
      },
    },
  },
  build: {
    sourcemap: false,
  },
});
