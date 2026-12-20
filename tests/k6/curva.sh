#!/bin/bash
# Mide p95/throughput de la imagen de producción con distintos límites de CPU (≈ planes de Render).
# Uso: curva.sh "<cpus> <mem>" ...   ej: curva.sh "0.1 512m" "0.5 512m"
set -u
B=$(cd "$(dirname "$0")/../.." && pwd)
OUT=${OUT:-/tmp/k6-res}; mkdir -p "$OUT"; chmod 777 "$OUT"  # k6 corre con otro uid
LEVELS=${LEVELS:-"1 3 5 10 20 40 80"}

for spec in "$@"; do
  read -r cpu mem <<<"$spec"
  docker rm -f sigmov-lt >/dev/null 2>&1
  docker run -d --name sigmov-lt --network host --cpus "$cpu" --memory "$mem" \
    -v "$B/.env:/app/.env:ro" -e APP_ENV=production -e APP_DEBUG=false -e LOG_LEVEL=error \
    sigmov-api:loadtest sh -c 'php artisan config:cache >/dev/null && php artisan route:cache >/dev/null && exec frankenphp php-server --listen :8080 --root public/' >/dev/null
  for i in $(seq 60); do curl -sf -o /dev/null localhost:8080/up && break; sleep 2; done
  for lvl in $LEVELS; do
    f="$OUT/cpu${cpu}_vus${lvl}.json"
    docker run --rm -i --network host -e API_URL=http://localhost:8080/api \
      -e EMAIL=secretaria@uleam.edu.ec -e PASSWORD=password -e VUS="$lvl" -e DURATION=40s \
      -v "$OUT:/out" grafana/k6 run --quiet --summary-export "/out/$(basename "$f")" - \
      < "$B/tests/k6/capacidad.js" >/dev/null 2>"$OUT/err_cpu${cpu}_vus${lvl}.log"
    read -r med p95 rps err < <(node -e 'try{const m=require(process.argv[1]).metrics;console.log(m.http_req_duration.med,m.http_req_duration["p(95)"],m.http_reqs.rate,m.http_req_failed.value)}catch(e){console.log("0 99999 0 NA")}' "$f")
    printf "cpu=%s vus=%s med=%.0fms p95=%.0fms rps=%.1f err=%s\n" "$cpu" "$lvl" "$med" "$p95" "$rps" "$err"
    # Sin sentido seguir subiendo cuando ya está saturado.
    awk "BEGIN{exit !($p95 > 6000)}" 2>/dev/null && break
  done
  docker rm -f sigmov-lt >/dev/null
done
