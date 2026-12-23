import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';

// Local development: the PHP API runs in XAMPP. The dev server proxies /api to it so the
// browser sees ONE origin (no CORS, and the device-proof "htu" is /api/v1/... as in production).
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '');
  const target = env.VITE_API_PROXY_TARGET || 'http://localhost';
  const prefix = env.VITE_API_PROXY_PREFIX || '/pos/backend/public_html';
  return {
    plugins: [react()],
    server: {
      port: 5173,
      strictPort: true,
      proxy: {
        '/api': { target, changeOrigin: true, rewrite: (p) => prefix + p },
        '/uploads': { target, changeOrigin: true, rewrite: (p) => prefix + p },
      },
    },
    build: { outDir: 'dist', sourcemap: false, chunkSizeWarningLimit: 600, manifest: true },
  };
});
