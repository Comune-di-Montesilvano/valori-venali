#!/usr/bin/env node
// Versioni declassate tra due package-lock.json (lockfile-refresh.yml).
// `npm update --before=<data>` risolve da zero: una versione già nel lock più giovane della
// data (Dependabot security update, autofix a 48h) torna indietro. L'attesa deve valere solo
// per le versioni NUOVE: con un declassamento il refresh di quel lockfile si salta (si
// riprova la notte dopo, finché la versione non supera l'attesa). Come ComunicaPA #540.
//
//   node .github/scripts/lock-downgrades.mjs <lock-prima> <lock-dopo>
// Stampa "pacchetto vecchia -> nuova" per ogni declassamento; exit 1 se ce ne sono.
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

/** Confronto semver semplificato (x.y.z[-pre]): <0, 0, >0. */
export function compareVersions(a, b) {
  const [ma, pa = ''] = a.split('-', 2), [mb, pb = ''] = b.split('-', 2);
  const na = ma.split('.').map(Number), nb = mb.split('.').map(Number);
  for (let i = 0; i < Math.max(na.length, nb.length); i++) {
    const d = (na[i] ?? 0) - (nb[i] ?? 0);
    if (d) return d;
  }
  if (pa === pb) return 0;
  if (!pa) return 1;   // 1.0.0 > 1.0.0-rc
  if (!pb) return -1;
  return pa < pb ? -1 : 1;
}

/** Declassamenti tra le sezioni `packages` di due lock npm (v2/v3). */
export function downgrades(before, after) {
  const out = [];
  for (const [path, pkg] of Object.entries(after.packages ?? {})) {
    const old = before.packages?.[path]?.version;
    if (!path || !old || !pkg.version) continue;
    if (compareVersions(pkg.version, old) < 0) out.push(`${path.replace(/^.*node_modules\//, '')} ${old} -> ${pkg.version}`);
  }
  return out;
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  const [a, b] = process.argv.slice(2).map((f) => JSON.parse(readFileSync(f, 'utf8')));
  const d = downgrades(a, b);
  for (const l of d) console.log(l);
  process.exit(d.length ? 1 : 0);
}
