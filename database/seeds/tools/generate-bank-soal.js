// Membangkitkan database/seeds/002_bank_soal.sql dari BANK_SOAL di assets/js/script.js.
// Soal TIDAK dikarang: diambil lewat soalBankPertemuan() (urutan opsi & kunci sama persis dengan frontend).
//
// Jalankan dari folder project:
//   node database/seeds/tools/generate-bank-soal.js
//
// script.js dijalankan di sandbox Node dengan localStorage tiruan (kosong) — tidak menyentuh data browser.
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const crypto = require('crypto');

const root = path.resolve(__dirname, '..', '..', '..');
const scriptPath = path.join(root, 'assets', 'js', 'script.js');
const outPath = path.join(root, 'database', 'seeds', '002_bank_soal.sql');

const noop = () => {};
const memori = {};
const storage = { getItem: k => (k in memori ? memori[k] : null), setItem: (k, v) => { memori[k] = String(v); }, removeItem: k => { delete memori[k]; } };
const sandbox = {
    console, Date, Math, JSON, Promise, setTimeout, clearTimeout, URLSearchParams, encodeURIComponent, decodeURIComponent,
    localStorage: storage, sessionStorage: storage, addEventListener: noop,
    document: { addEventListener: noop, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, body: { dataset: {} } },
    location: { href: '', pathname: '/x', search: '' },
};
sandbox.window = sandbox;
vm.createContext(sandbox);
vm.runInContext(`${fs.readFileSync(scriptPath, 'utf8')}
;globalThis.__bank = MAPEL_OPTIONS.map(m => ({ mapel: m.nama, pertemuan: Array.from({ length: 12 }, (_, i) => soalBankPertemuan(m.nama, i + 1)) }));`, sandbox);

// Hash isi soal — SAMA dengan hashSoal() di database/migrations/import_localstorage.php
function hashSoal(s) {
    const data = s.tipe === 'jodoh'
        ? [s.tipe, s.teks, s.kiri || [], s.opsi || [], s.kunci || [], s.pembahasan || '']
        : [s.tipe, s.teks, s.opsi || [], Number(s.kunci), s.pembahasan || ''];
    return crypto.createHash('sha256').update(JSON.stringify(data), 'utf8').digest('hex');
}

const q = v => `'${String(v).replace(/\\/g, '\\\\').replace(/'/g, "''")}'`;
const baris = [];
let jumlahSoal = 0;
let jumlahOpsi = 0;
baris.push('-- =====================================================================');
baris.push('-- Seed BANK SOAL DelLearn (5 mapel x 12 pertemuan; PG + Benar/Salah)');
baris.push('-- DIBANGKITKAN OTOMATIS oleh database/seeds/tools/generate-bank-soal.js dari BANK_SOAL di');
baris.push('-- assets/js/script.js. Jangan diedit manual — ubah sumbernya lalu bangkitkan ulang.');
baris.push('-- Butuh seed 001_mata_pelajaran.sql. Aman dijalankan ulang: soal dengan ref_bank yang sudah ada dilewati.');
baris.push('-- =====================================================================');
baris.push('SET NAMES utf8mb4;');
baris.push('START TRANSACTION;');
for (const { mapel, pertemuan } of sandbox.__bank) {
    pertemuan.forEach((bank, i) => {
        if (!bank) {
            return;
        }
        const nomor = i + 1;
        baris.push(`-- ${mapel} · Pertemuan ${nomor}`);
        for (const s of [...bank.pg, ...bank.bs]) {
            jumlahSoal++;
            // sumber = 'data_awal': bank soal adalah data bawaan aplikasi (perubahan 002, M8 Tahap 6c)
            baris.push(`INSERT INTO soal (tipe, teks, pembahasan, mata_pelajaran_id, bank_pertemuan, ref_bank, hash_konten, sumber)`
                + ` SELECT ${q(s.tipe)}, ${q(s.teks)}, ${q(s.pembahasan || '')}, mp.id, ${nomor}, ${q(s.ref)}, ${q(hashSoal(s))}, 'data_awal'`
                + ` FROM mata_pelajaran mp WHERE mp.nama = ${q(mapel)}`
                + ` AND NOT EXISTS (SELECT 1 FROM soal x WHERE x.ref_bank = ${q(s.ref)} AND x.kelas_id IS NULL);`);
            baris.push('SET @baru = ROW_COUNT(); SET @s = LAST_INSERT_ID();');
            const nilaiOpsi = s.opsi.map((teks, u) => `(@s, ${u + 1}, ${q(teks)}, ${u === s.kunci ? 1 : 0})`);
            jumlahOpsi += nilaiOpsi.length;
            baris.push(`INSERT INTO opsi_jawaban (soal_id, urutan, teks, is_benar) SELECT * FROM (${s.opsi.map((teks, u) => `SELECT @s AS a, ${u + 1} AS b, ${q(teks)} AS c, ${u === s.kunci ? 1 : 0} AS d`).join(' UNION ALL ')}) o WHERE @baru = 1;`);
        }
    });
}
baris.push('COMMIT;');
baris.push(`-- Total: ${jumlahSoal} soal, ${jumlahOpsi} pilihan jawaban.`);
fs.writeFileSync(outPath, `${baris.join('\n')}\n`, 'utf8');
console.log(`Ditulis: ${path.relative(root, outPath)} (${jumlahSoal} soal, ${jumlahOpsi} opsi)`);
