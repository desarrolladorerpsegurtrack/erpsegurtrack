// Deja la PWA lista para abrirse sin conexión. Con red pide primero al
// servidor, así cada versión nueva llega sola; sin red usa lo guardado.
const CACHE = 'erptecnico';
const BASE = self.registration.scope;

// Lo que la app pide recién al usarlo: si fuera la primera vez sin red, fallaría.
const PREVIOS = [
  '',
  'manifest.json',
  'favicon.png',
  'icons/Icon-192.png',
  'sqflite_sw.js',
  'sqlite3.wasm',
  'assets/packages/record_web/assets/js/record.worklet.js',
];

self.addEventListener('install', (evento) => {
  self.skipWaiting();
  evento.waitUntil(
    caches.open(CACHE).then((cache) =>
      Promise.allSettled(PREVIOS.map((ruta) => cache.add(BASE + ruta))),
    ),
  );
});

self.addEventListener('activate', (evento) => evento.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (evento) => {
  const pedido = evento.request;
  if (pedido.method !== 'GET') return;
  const url = new URL(pedido.url);
  // Letras de respaldo que el navegador baja si falta algún carácter.
  if (url.host === 'fonts.gstatic.com') {
    evento.respondWith(
      caches.match(pedido).then((guardada) => guardada || guardar(pedido, fetch(pedido))),
    );
    return;
  }
  // Las API y los archivos subidos no se guardan: solo la app.
  if (!pedido.url.startsWith(BASE)) return;
  // Se guarda sin la versión (?v=), para encontrarlo sin conexión.
  const clave = url.origin + url.pathname;
  evento.respondWith(
    guardar(clave, fetch(pedido.url, { cache: 'no-cache' })).catch(() =>
      caches.match(clave).then((guardada) => guardada || caches.match(BASE)),
    ),
  );
});

async function guardar(clave, respuesta) {
  const r = await respuesta;
  if (r.ok) {
    const copia = r.clone();
    caches.open(CACHE).then((cache) => cache.put(clave, copia));
  }
  return r;
}
