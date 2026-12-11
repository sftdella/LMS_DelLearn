// Melengkapi file ekspor browser menjadi data LENGKAP seperti yang dilihat aplikasi DelLearn.
//
// Mengapa perlu: aplikasi hanya menyimpan koleksi yang pernah diubah. Koleksi yang belum pernah disimpan
// TIDAK ada di localStorage — aplikasi memakai data bawaan (DATA_AWAL) yang dihitung oleh script.js.
// Alat ini menjalankan assets/js/script.js di sandbox Node pada SALINAN data ekspor:
//   1. migrasiData() aplikasi dijalankan pada salinan (data lama dinaikkan ke skema terbaru, sama seperti browser);
//   2. setiap koleksi dibaca lewat getKoleksi()/getKelasTersimpan() (tersimpan → apa adanya; belum → data bawaan);
//   3. soal TO yang belum disusun dimaterialisasi lewat getSoalTO() (soal bank, lengkap dengan ref);
//   4. script.js dijalankan sekali lagi dengan localStorage KOSONG (= data bawaan) → identikBawaan berisi id record
//      yang isinya sama persis dengan data bawaan (dipakai importer untuk penanda sumber 'data_awal').
// Browser & file ekspor asli TIDAK diubah.
//
// Pemakaian (dari folder project):
//   node database/migrations/tools/lengkapi-ekspor.js <ekspor-browser.json> <keluaran-lengkap.json>
//   node database/migrations/tools/lengkapi-ekspor.js --bawaan <keluaran-lengkap.json>   (hanya data bawaan)
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const [, , masuk, keluar] = process.argv;
if (!masuk || !keluar) {
    console.error('Pemakaian: node lengkapi-ekspor.js <ekspor-browser.json | --bawaan> <keluaran-lengkap.json>');
    process.exit(2);
}
const root = path.resolve(__dirname, '..', '..', '..');
const scriptPath = path.join(root, 'assets', 'js', 'script.js');

let ekspor = { format: 'dellearn-localstorage-export', versi: 1, diekspor: null, asal: 'data bawaan', localStorage: {}, indexedDB: { tersedia: false, files: [] } };
if (masuk !== '--bawaan') {
    ekspor = JSON.parse(fs.readFileSync(masuk, 'utf8'));
    if (ekspor.format !== 'dellearn-localstorage-export') {
        console.error('File bukan hasil export-localstorage.html (format tidak dikenal).');
        process.exit(2);
    }
}

// localStorage tiruan berisi SALINAN data ekspor. Sesi login tidak dimuat agar getter tidak dibatasi role.
const memori = {};
for (const [k, v] of Object.entries(ekspor.localStorage || {})) {
    if (k !== 'dellearn.auth.v1') {
        memori[k] = typeof v === 'string' ? v : JSON.stringify(v);
    }
}
const kunciAwal = new Set(Object.keys(memori));
const isiScript = fs.readFileSync(scriptPath, 'utf8');
const noop = () => {};

// Jalankan script.js di sandbox baru dengan localStorage tiruan `mem` lalu kembalikan hasil __lengkapi().
function jalankan(mem) {
    const storage = {
        getItem: k => (Object.prototype.hasOwnProperty.call(mem, k) ? mem[k] : null),
        setItem: (k, v) => { mem[k] = String(v); },
        removeItem: k => { delete mem[k]; },
        key: i => Object.keys(mem)[i] ?? null,
        get length() { return Object.keys(mem).length; },
    };
    const sandbox = {
        console, Date, Math, JSON, Promise, setTimeout, clearTimeout, URLSearchParams, encodeURIComponent, decodeURIComponent,
        localStorage: storage, sessionStorage: { getItem: () => null, setItem: noop, removeItem: noop }, addEventListener: noop,
        document: { addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, body: { dataset: {} } },
        location: { href: '', pathname: '/x', search: '' },
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(`${isiScript}
;globalThis.__lengkapi = () => {
  const sebelum = bacaVersiSkema();
  const catatan = migrasiData();
  const koleksi = { kelas: getKelasTersimpan() };
  const tersimpan = { kelas: Array.isArray(readStorage()) };
  Object.keys(STORAGE_KEYS).filter(n => n !== 'kelas' && n !== 'banksoal').forEach(n => {
    koleksi[n] = getKoleksi(n);
    tersimpan[n] = Array.isArray(readKoleksi(n));
  });
  // Soal TO yang belum disusun Pengajar/Admin: soal otomatis dari bank (sama dengan yang dikerjakan peserta)
  koleksi.to = koleksi.to.map(t => (Array.isArray(t.soal) ? t : { ...t, soalOtomatis: getSoalTO(t) }));
  return { sebelum, sesudah: bacaVersiSkema(), catatan, koleksi, tersimpan, kunciKoleksi: STORAGE_KEYS };
};`, sandbox);
    return sandbox.__lengkapi();
}

// JSON dengan kunci objek diurutkan → dua record sama isinya walau urutan kuncinya beda
const kanonik = v => JSON.stringify(v, (k, x) => (x && typeof x === 'object' && !Array.isArray(x)
    ? Object.fromEntries(Object.keys(x).sort().map(n => [n, x[n]])) : x));

const hasil = jalankan(memori);

// Data bawaan aplikasi (localStorage kosong) sebagai pembanding: record yang id & SELURUH isinya sama persis dengan
// data bawaan dicatat di identikBawaan → importer menandainya sumber 'data_awal' (isi & relasi tidak diubah).
const bawaan = jalankan({});
const identikBawaan = {};
for (const [nama, list] of Object.entries(hasil.koleksi)) {
    const peta = new Map((bawaan.koleksi[nama] || []).map(r => [r && r.id, kanonik(r)]));
    identikBawaan[nama] = list.filter(r => r && r.id !== undefined && peta.get(r.id) === kanonik(r)).map(r => r.id);
}
const kunciDipakai = new Set([...Object.values(hasil.kunciKoleksi), 'dellearn.schema.v1', 'dellearn.auth.v1']);
const kunciLain = Object.keys(ekspor.localStorage || {}).filter(k => !kunciDipakai.has(k));
const keluaran = {
    format: 'dellearn-ekspor-lengkap',
    versi: 1,
    dibuat: new Date().toISOString(),
    sumber: { file: masuk === '--bawaan' ? null : path.basename(masuk), diekspor: ekspor.diekspor, asal: ekspor.asal },
    skema: { sebelum: hasil.sebelum, sesudah: hasil.sesudah, catatanMigrasiAplikasi: hasil.catatan },
    tersimpan: hasil.tersimpan,
    identikBawaan,
    kunciDiabaikan: kunciLain,
    kunciDariBrowser: [...kunciAwal].sort(),
    koleksi: hasil.koleksi,
    indexedDB: ekspor.indexedDB || { tersedia: false, files: [] },
};
fs.writeFileSync(keluar, JSON.stringify(keluaran), 'utf8');
console.log(`Ditulis: ${keluar}`);
console.log(`Skema aplikasi: v${hasil.sebelum} → v${hasil.sesudah}${hasil.catatan.length ? ` (${hasil.catatan.length} catatan migrasi aplikasi)` : ''}`);
for (const [nama, list] of Object.entries(hasil.koleksi)) {
    console.log(`  ${nama.padEnd(13)} ${String(list.length).padStart(5)} data  (${hasil.tersimpan[nama] ? 'tersimpan di browser' : 'DATA BAWAAN aplikasi'}; `
        + `${identikBawaan[nama].length} identik dengan data bawaan)`);
}
if (kunciLain.length) {
    console.log(`Kunci lama/lain (tidak dimigrasi, sudah dipindah aplikasi): ${kunciLain.join(', ')}`);
}
