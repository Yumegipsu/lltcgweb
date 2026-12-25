// Local check of the Tour code helpers in client/js/tour-mode.js. Run: node scripts/test_tour_seed.mjs
// The helpers sit between two marker comments inside the module; only that block is evaluated here,
// so no browser is needed. The same vectors are checked on the server side (tests/Engine/TourSeedTest.php).
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const src = fs.readFileSync(path.join(root, 'client/js/tour-mode.js'), 'utf8');
const open = src.indexOf('// <tour-seed-helpers>');
const close = src.indexOf('// </tour-seed-helpers>');
if (open < 0 || close < open) {
  console.log('FAIL seed helper markers not found in client/js/tour-mode.js');
  process.exit(1);
}
const block = src.slice(open, close);
const H = new Function(`'use strict';\n${block}\nreturn { SEED_ALPHABET, SEED_WEIGHTS, SEED_STARTERS, seedNormalize, seedChecksum, seedCheck, seedFormat };`)();

let fails = 0;
const ok = (cond, msg) => { if (!cond) { fails++; console.log('FAIL', msg); } else console.log('ok  ', msg); };
const eq = (got, want, msg) => ok(JSON.stringify(got) === JSON.stringify(want), `${msg} (got ${JSON.stringify(got)}, want ${JSON.stringify(want)})`);

// Shared constants
eq(H.SEED_ALPHABET, '0123456789ABCDEFGHJKMNPQRSTVWXYZ', 'alphabet is Crockford base32');
eq(H.SEED_WEIGHTS, [3, 5, 7, 11, 13, 17, 19], 'checksum weights');
eq(H.SEED_STARTERS, ['muse', 'sunshine', 'nijigasaki', 'liella', 'hasunosora', 'nijigasaki_cheer', 'superstar_cheer'], 'deck order');

// Reference encoder, written from the design text (the client itself never encodes).
function encode(gen, starter, n) {
  const A = H.SEED_ALPHABET;
  const deckIndex = H.SEED_STARTERS.indexOf(starter);
  let first7 = A[gen];
  // 30-bit payload: 3 bits of deck index, then the 27-bit number; six characters, top five bits first.
  const top = deckIndex * 4 + Math.floor(n / 2 ** 25);
  first7 += A[top];
  let rest = n % 2 ** 25;
  for (let shift = 20; shift >= 0; shift -= 5) first7 += A[Math.floor(rest / 2 ** shift) % 32];
  let sum = 0;
  for (let i = 0; i < 7; i++) sum += H.SEED_WEIGHTS[i] * A.indexOf(first7[i]);
  return first7 + A[sum % 32];
}

// The three vectors from the design
const vectors = [
  [1, 'liella', 1234567, '1C15NM77'],
  [1, 'muse', 0, '10000003'],
  [1, 'superstar_cheer', 134217727, '1VZZZZZ7'],
];
for (const [gen, starter, n, code] of vectors) {
  eq(encode(gen, starter, n), code, `encode (${gen}, ${starter}, ${n})`);
  eq(H.seedChecksum(code.slice(0, 7)), code[7], `checksum of ${code}`);
  eq(H.seedCheck(code), { ok: true, code, starter }, `seedCheck accepts ${code}`);
}

// Every deck index decodes to its starter; random numbers round-trip
let state = 12345;
const rnd = (m) => { state = (state * 1103515245 + 12345) % 2147483648; return state % m; };
let roundTrip = true;
for (let i = 0; i < 300; i++) {
  const starter = H.SEED_STARTERS[i % 7];
  const code = encode(1, starter, rnd(134217728));
  const res = H.seedCheck(code);
  if (!res.ok || res.starter !== starter || res.code !== code) { roundTrip = false; console.log('     bad round trip', code, JSON.stringify(res)); break; }
}
ok(roundTrip, '300 generated codes are accepted with the right deck');

// Normalisation
eq(H.seedNormalize('1c15-nm77'), '1C15NM77', 'lower case and dash');
eq(H.seedNormalize('  1C15 NM77\n'), '1C15NM77', 'spaces and line breaks');
eq(H.seedNormalize('IOLU'), '101V', 'O, I, L, U read as 0, 1, 1, V');
eq(H.seedNormalize('ｌｃ１５'), '', 'full-width characters are dropped, not converted');
eq(H.seedNormalize(null), '', 'null is empty');
eq(H.seedCheck('1c15-nm77').ok, true, 'seedCheck accepts the written form');
eq(H.seedCheck('lCl5-NM77'), { ok: true, code: '1C15NM77', starter: 'liella' }, 'a code written with L for 1');
eq(H.seedCheck('IOOOOOO3'), { ok: true, code: '10000003', starter: 'muse' }, 'a code written with I and O');

// Display form
eq(H.seedFormat('1C15NM77'), '1C15-NM77', 'display form');
eq(H.seedFormat('1c15nm77'), '1C15-NM77', 'display form normalises');
eq(H.seedFormat('1C1'), '1C1', 'short input has no dash');
eq(H.seedFormat('1C15NM77EXTRA'), '1C15-NM77', 'display form keeps eight characters');

// Rejections
eq(H.seedCheck(''), { ok: false, reason: 'seed_invalid' }, 'empty');
eq(H.seedCheck('1C15NM7'), { ok: false, reason: 'seed_invalid' }, 'seven characters');
eq(H.seedCheck('1C15NM777'), { ok: false, reason: 'seed_invalid' }, 'nine characters');
eq(H.seedCheck('2C15NM77').reason, 'seed_version', 'another generation');
eq(H.seedCheck('0C15NM77').reason, 'seed_invalid', 'generation 0 does not exist');
eq(H.seedCheck('1C15NM78').reason, 'seed_checksum', 'wrong check character');
// Deck index 7 with a correct check character is still not a code.
const deck7 = '1W00000';
eq(H.seedCheck(deck7 + H.seedChecksum(deck7)), { ok: false, reason: 'seed_invalid' }, 'deck index 7');

// Every single-character substitution of every vector is rejected
let caught = 0;
let missed = 0;
for (const [, , , code] of vectors) {
  for (let i = 0; i < 8; i++) {
    for (const ch of H.SEED_ALPHABET) {
      if (ch === code[i]) continue;
      const bad = code.slice(0, i) + ch + code.slice(i + 1);
      if (H.seedCheck(bad).ok) { missed++; console.log('     accepted a wrong code', bad); } else caught++;
    }
  }
}
ok(missed === 0 && caught === 3 * 8 * 31, `every single wrong character is caught (${caught} tried)`);

console.log(fails ? `\n${fails} FAILED` : '\nall passed');
process.exit(fails ? 1 : 0);
