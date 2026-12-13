/* ==========================================================
   DelLearn — Lapisan API (Milestone 8)
   Satu-satunya tempat yang berbicara dengan backend (backend/public):
   - alamat API dihitung dari lokasi file ini (bekerja di index.html maupun pages/*.html);
   - cookie session dikirim otomatis (same-origin), tidak pernah disimpan di localStorage;
   - token CSRF disimpan di memori dan dikirim pada POST/PUT/DELETE; bila kedaluwarsa diambil ulang sekali;
   - hasil SELALU berbentuk { ok, status, data, pesan, errors } — tidak ada permintaan yang gagal diam-diam;
   - 401 (session berakhir) diteruskan ke penanganan halaman (kembali ke login);
   - 403 "wajib ganti password" (akun dengan password awal) diteruskan ke penanganan halaman (ke halaman ganti password).
   Dimuat SEBELUM script.js.
   ========================================================== */

(function (global) {
    'use strict';

    // .../assets/js/api.js → akar project (.../) → API (.../backend/public)
    const skrip = document.currentScript;
    // Isi halaman disembunyikan sampai session diperiksa server (dilepas script.js: selesaiMemuat)
    document.documentElement.classList.add('dl-memuat');
    const AKAR = skrip && skrip.src ? skrip.src.replace(/assets\/js\/api\.js(?:[?#].*)?$/, '') : '';
    const BASE = `${AKAR}backend/public`;

    const PESAN_JARINGAN = 'Tidak dapat terhubung ke server DelLearn. Periksa koneksi atau pastikan server (XAMPP) sedang berjalan, lalu coba lagi.';
    const PESAN_RESPON_RUSAK = 'Respons server tidak dapat dibaca. Coba lagi beberapa saat lagi.';
    const METODE_UBAH = ['POST', 'PUT', 'PATCH', 'DELETE'];

    let csrfToken = null;
    let penangan401 = null;
    let penanganWajibGanti = null;

    function setCsrf(token) {
        csrfToken = typeof token === 'string' && token ? token : null;
    }

    function hasilGagal(status, pesan, errors = {}) {
        return { ok: false, status, data: null, pesan, errors: errors && typeof errors === 'object' ? errors : {} };
    }

    // Satu permintaan HTTP → { ok, status, data, pesan, errors }. Tidak pernah melempar error.
    async function kirim(method, path, { body, form } = {}) {
        const opsi = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (form instanceof FormData) {
            opsi.body = form;   // Content-Type multipart diisi browser
        } else if (body !== undefined) {
            opsi.headers['Content-Type'] = 'application/json';
            opsi.body = JSON.stringify(body);
        }
        if (METODE_UBAH.includes(method) && csrfToken) {
            opsi.headers['X-CSRF-Token'] = csrfToken;
        }
        let res;
        try {
            res = await fetch(BASE + path, opsi);
        } catch (error) {
            return hasilGagal(0, PESAN_JARINGAN);
        }
        // Batas ukuran request platform hosting (mis. Vercel ±4,5 MB) ditolak sebelum sampai ke PHP → bukan JSON
        if (res.status === 413) {
            const pesan413 = 'Ukuran file melebihi batas unggah server online (sekitar 4 MB). Perkecil atau kompres file, lalu coba lagi.';
            return hasilGagal(413, pesan413, { file: pesan413 });
        }
        let json = null;
        try {
            json = await res.json();
        } catch (error) {
            return hasilGagal(res.status, PESAN_RESPON_RUSAK);
        }
        if (!json || typeof json !== 'object') {
            return hasilGagal(res.status, PESAN_RESPON_RUSAK);
        }
        if (json.ok === true && res.ok) {
            const data = json.data ?? null;
            if (data && typeof data.csrfToken === 'string') {
                setCsrf(data.csrfToken);   // login / me / csrf memperbarui token
            }
            return { ok: true, status: res.status, data, pesan: '', errors: {} };
        }
        return hasilGagal(res.status, String(json.pesan || PESAN_RESPON_RUSAK), json.errors);
    }

    async function ambilCsrf() {
        const hasil = await kirim('GET', '/auth/csrf');
        return hasil.ok;
    }

    const tokenDitolak = hasil => hasil.status === 403 && /CSRF/i.test(hasil.pesan);

    /**
     * Permintaan API. opsi: { body } (JSON), { form } (FormData), { abaikan401: true } untuk permintaan
     * yang memang boleh 401 (cek sesi, login) sehingga tidak memicu pengalihan ke halaman login.
     */
    async function request(method, path, opsi = {}) {
        const m = String(method).toUpperCase();
        if (METODE_UBAH.includes(m) && !csrfToken) {
            await ambilCsrf();
        }
        let hasil = await kirim(m, path, opsi);
        // Token kedaluwarsa / session baru → ambil token baru lalu coba sekali lagi
        if (METODE_UBAH.includes(m) && tokenDitolak(hasil) && await ambilCsrf()) {
            hasil = await kirim(m, path, opsi);
        }
        if (hasil.status === 401 && !opsi.abaikan401 && typeof penangan401 === 'function') {
            penangan401(hasil);
        }
        // Akun dengan password awal: server menolak semua API selain ganti password (403 + errors.wajibGantiPassword)
        if (hasil.status === 403 && hasil.errors.wajibGantiPassword && typeof penanganWajibGanti === 'function') {
            penanganWajibGanti(hasil);
        }
        return hasil;
    }

    global.DelLearnApi = Object.freeze({
        BASE,
        AKAR,
        request,
        get: (path, opsi) => request('GET', path, opsi),
        post: (path, body, opsi = {}) => request('POST', path, { ...opsi, body }),
        put: (path, body, opsi = {}) => request('PUT', path, { ...opsi, body }),
        del: (path, opsi) => request('DELETE', path, opsi),
        unggah: (path, form, opsi = {}) => request('POST', path, { ...opsi, form }),
        // Alamat unduh berkas berizin, mis. url "/berkas/12" dari respons API
        urlBerkas: url => (url ? BASE + url : ''),
        setCsrf,
        saat401: fn => {
            penangan401 = fn;
        },
        saatWajibGantiPassword: fn => {
            penanganWajibGanti = fn;
        },
        PESAN_JARINGAN,
    });
})(window);
