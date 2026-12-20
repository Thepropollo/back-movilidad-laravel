// Prueba de capacidad (breakpoint) de la API SIGMOV.
// Sube usuarios virtuales por escalones y se detiene sola cuando la API se degrada.
// Uso: docker run --rm -i -e EMAIL=... -e PASSWORD=... grafana/k6 run - < tests/k6/capacidad.js
import http from 'k6/http';
import { check, sleep, fail } from 'k6';

const API = __ENV.API_URL || 'https://movilidaduleam-api.onrender.com/api';
const MAX_VUS = Number(__ENV.MAX_VUS || 200);

// Escalones de 1 min: 10, 25, 50, 75, 100, 150, 200 usuarios simultáneos.
const steps = [10, 25, 50, 75, 100, 150, 200].filter((v) => v <= MAX_VUS);

// Con VUS=n corre n usuarios fijos durante DURATION y sin abortar: un punto de la curva.
const fixed = __ENV.VUS
  ? { executor: 'constant-vus', vus: Number(__ENV.VUS), duration: __ENV.DURATION || '45s' }
  : null;

export const options = {
  scenarios: {
    capacidad: fixed || {
      executor: 'ramping-vus',
      startVUs: 1,
      stages: steps.flatMap((v) => [
        { duration: '20s', target: v },
        { duration: '40s', target: v },
      ]),
      gracefulRampDown: '10s',
    },
  },
  thresholds: fixed ? {} : {
    // Si se rompe cualquiera de estos, k6 aborta: ese escalón marca el límite.
    http_req_failed: [{ threshold: 'rate<0.05', abortOnFail: true, delayAbortEval: '30s' }],
    http_req_duration: [{ threshold: 'p(95)<3000', abortOnFail: true, delayAbortEval: '30s' }],
  },
};

const jsonHeaders = { 'Content-Type': 'application/json', Accept: 'application/json' };

// Un solo login para todos los VUs: el login tiene throttle (10/min por correo+IP).
export function setup() {
  if (!__ENV.EMAIL || !__ENV.PASSWORD) fail('Define EMAIL y PASSWORD como variables de entorno');

  // Render puede estar dormido: el primer intento despierta la instancia.
  let res;
  for (let i = 0; i < 5; i++) {
    res = http.post(`${API}/login`, JSON.stringify({ email: __ENV.EMAIL, password: __ENV.PASSWORD }), {
      headers: jsonHeaders,
      timeout: '90s',
    });
    if (res.status === 200) break;
    sleep(10);
  }
  if (res.status !== 200) fail(`Login falló: ${res.status} ${res.body}`);
  const token = res.json('data.access_token');
  if (!token) fail(`No encontré el token en la respuesta del login: ${res.body}`);
  return { token };
}

export default function ({ token }) {
  const params = { headers: { ...jsonHeaders, Authorization: `Bearer ${token}` } };

  // Lo que hace un usuario típico al entrar: perfil, alertas y su lista de solicitudes.
  const [me, alertas, solicitudes] = http.batch([
    ['GET', `${API}/me`, null, params],
    ['GET', `${API}/alertas`, null, params],
    ['GET', `${API}/solicitudes`, null, params],
  ]);

  check(me, { 'me 200': (r) => r.status === 200 });
  check(alertas, { 'alertas 200': (r) => r.status === 200 });
  check(solicitudes, { 'solicitudes 200': (r) => r.status === 200 });

  sleep(1 + Math.random() * 2); // tiempo de lectura del usuario
}
