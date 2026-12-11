<?php
/**
 * Daftar semua endpoint API. Setiap rute WAJIB memilih tingkat akses: publik / login / role.
 * POST/PUT/PATCH/DELETE otomatis diperiksa CSRF (lihat Core/Router.php).
 *
 * Pola untuk Milestone 3+:
 *   $r->role(['admin'], 'POST', '/kelas', fn (Request $q) => $l->kelasController()->tambah($q));
 *   $r->login('GET', '/kelas/{id}', ...)   → di controller: AksesService::pastikanKelas($user, $id)
 * Rute publik baru HARUS ditambahkan ke daftar izin di backend/tests/uji_api.php (bagian rute publik).
 */

declare(strict_types=1);

use DelLearn\Controllers\AuthController;
use DelLearn\Core\Request;
use DelLearn\Core\Router;
use DelLearn\Layanan;

return static function (Router $r, Layanan $l): void {
    // ---- Publik ----
    $r->publik('GET', '/health', fn (Request $q) => $l->sistemController()->health($q));
    $r->publik('GET', '/auth/csrf', fn (Request $q) => AuthController::csrf($q));
    $r->publik('POST', '/auth/login', fn (Request $q) => $l->authController()->login($q));          // + CSRF otomatis

    // ---- Wajib login ----
    $r->login('POST', '/auth/logout', fn (Request $q) => $l->authController()->logout($q));         // + CSRF otomatis
    $r->login('GET', '/auth/me', fn (Request $q) => $l->authController()->me($q));
    // Ganti password sendiri; satu-satunya rute data yang terbuka bagi akun dengan password awal (AuthMiddleware)
    $r->login('POST', '/auth/ganti-password', fn (Request $q) => $l->authController()->gantiPassword($q));  // + CSRF otomatis

    // Pemeriksaan akses (fondasi; aturan kelas/peserta per role ada di AksesService)
    $r->login('GET', '/akses/kelas/{id}', fn (Request $q) => $l->aksesController()->kelas($q));
    $r->login('GET', '/akses/peserta/{id}', fn (Request $q) => $l->aksesController()->peserta($q));

    // ---- Role tertentu ----
    $r->role(['admin'], 'GET', '/sistem/status', fn (Request $q) => $l->sistemController()->status($q));

    // ==== Milestone 3 — Master data ====
    // Mata pelajaran & kelas (daftar/detail disaring per role di KelasService + AksesService)
    $r->login('GET', '/mapel', fn (Request $q) => $l->kelasController()->mapel($q));
    $r->login('GET', '/kelas', fn (Request $q) => $l->kelasController()->daftar($q));
    $r->login('GET', '/kelas/{id}', fn (Request $q) => $l->kelasController()->detail($q));
    $r->role(['admin'], 'POST', '/kelas', fn (Request $q) => $l->kelasController()->tambah($q));
    $r->role(['admin'], 'PUT', '/kelas/{id}', fn (Request $q) => $l->kelasController()->ubah($q));
    $r->role(['admin'], 'DELETE', '/kelas/{id}', fn (Request $q) => $l->kelasController()->hapus($q));

    // Pengajar (Admin; pengajar boleh melihat datanya sendiri — diperiksa di PengajarService)
    $r->role(['admin'], 'GET', '/pengajar', fn (Request $q) => $l->pengajarController()->daftar($q));
    $r->login('GET', '/pengajar/{id}', fn (Request $q) => $l->pengajarController()->detail($q));
    $r->role(['admin'], 'POST', '/pengajar', fn (Request $q) => $l->pengajarController()->tambah($q));
    $r->role(['admin'], 'PUT', '/pengajar/{id}', fn (Request $q) => $l->pengajarController()->ubah($q));
    $r->role(['admin'], 'DELETE', '/pengajar/{id}', fn (Request $q) => $l->pengajarController()->hapus($q));

    // Peserta & keanggotaan kelas (daftar/detail disaring per role di PesertaService + AksesService)
    $r->login('GET', '/peserta', fn (Request $q) => $l->pesertaController()->daftar($q));
    $r->login('GET', '/peserta/{id}', fn (Request $q) => $l->pesertaController()->detail($q));
    $r->role(['admin', 'pengajar'], 'GET', '/kelas/{id}/peserta', fn (Request $q) => $l->pesertaController()->daftarKelas($q));
    $r->role(['admin'], 'POST', '/peserta', fn (Request $q) => $l->pesertaController()->tambah($q));
    $r->role(['admin'], 'PUT', '/peserta/{id}', fn (Request $q) => $l->pesertaController()->ubah($q));   // termasuk pindah kelas
    $r->role(['admin'], 'DELETE', '/peserta/{id}', fn (Request $q) => $l->pesertaController()->hapus($q));

    // Pertemuan (lihat: siapa pun yang boleh mengakses kelasnya; kelola: Admin & pengampu — dicek di PertemuanService)
    $r->login('GET', '/kelas/{id}/pertemuan', fn (Request $q) => $l->pertemuanController()->daftar($q));
    $r->login('GET', '/pertemuan/{id}', fn (Request $q) => $l->pertemuanController()->detail($q));
    $r->role(['admin', 'pengajar'], 'POST', '/kelas/{id}/pertemuan', fn (Request $q) => $l->pertemuanController()->tambah($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/pertemuan/{id}', fn (Request $q) => $l->pertemuanController()->ubah($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/pertemuan/{id}/akses', fn (Request $q) => $l->pertemuanController()->aturAkses($q));
    $r->role(['admin', 'pengajar'], 'DELETE', '/pertemuan/{id}', fn (Request $q) => $l->pertemuanController()->hapus($q));

    // ==== Milestone 4 — Materi & file ====
    // Berkas: upload (multipart, CSRF otomatis) & unduh berizin (hak akses = hak membaca pemakainya)
    $r->role(['admin', 'pengajar'], 'POST', '/berkas', fn (Request $q) => $l->berkasController()->unggah($q));
    $r->login('GET', '/berkas/{id}', fn (Request $q) => $l->berkasController()->unduh($q));
    // Modul (lihat: disaring per role & jadwal pertemuan di ModulService; kelola: Admin & pengampu)
    $r->login('GET', '/modul', fn (Request $q) => $l->modulController()->daftar($q));
    $r->login('GET', '/modul/{id}', fn (Request $q) => $l->modulController()->detail($q));
    $r->role(['admin', 'pengajar'], 'POST', '/modul', fn (Request $q) => $l->modulController()->tambah($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/modul/{id}', fn (Request $q) => $l->modulController()->ubah($q));
    $r->role(['admin', 'pengajar'], 'DELETE', '/modul/{id}', fn (Request $q) => $l->modulController()->hapus($q));
    // Progres modul: peserta mencatat; Admin & pengampu memantau
    $r->role(['peserta'], 'PUT', '/modul/{id}/progres', fn (Request $q) => $l->modulController()->catatProgres($q));
    $r->role(['admin', 'pengajar'], 'GET', '/modul/{id}/progres', fn (Request $q) => $l->modulController()->pemantauan($q));

    // ==== Milestone 5 — Evaluasi & pengerjaan ====
    // Pretest / Aktivitas Interaktif / Latihan Soal / Kuis (lihat: staf lengkap, peserta tanpa kunci + jadwal + kunci alur)
    $r->login('GET', '/evaluasi', fn (Request $q) => $l->evaluasiController()->daftar($q));
    $r->login('GET', '/evaluasi/{id}', fn (Request $q) => $l->evaluasiController()->detail($q));
    $r->role(['admin', 'pengajar'], 'POST', '/evaluasi', fn (Request $q) => $l->evaluasiController()->tambah($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/evaluasi/{id}', fn (Request $q) => $l->evaluasiController()->ubah($q));
    $r->role(['admin', 'pengajar'], 'DELETE', '/evaluasi/{id}', fn (Request $q) => $l->evaluasiController()->hapus($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/evaluasi/{id}/urutan', fn (Request $q) => $l->evaluasiController()->geserUrutan($q));
    // Kelola Soal (Pretest, Latihan, Kuis, TO) — Admin & pengampu
    $r->role(['admin', 'pengajar'], 'GET', '/evaluasi/{id}/soal', fn (Request $q) => $l->evaluasiController()->soal($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/evaluasi/{id}/soal', fn (Request $q) => $l->evaluasiController()->simpanSoal($q));
    // Try Out PTS/PAS: jadwal dikelola Admin; Pengajar melihat; peserta melihat TO kelasnya
    $r->login('GET', '/tryout', fn (Request $q) => $l->evaluasiController()->daftarTO($q));
    $r->login('GET', '/tryout/{id}', fn (Request $q) => $l->evaluasiController()->detailTO($q));
    $r->role(['admin'], 'POST', '/tryout', fn (Request $q) => $l->evaluasiController()->tambahTO($q));
    $r->role(['admin'], 'PUT', '/tryout/{id}', fn (Request $q) => $l->evaluasiController()->ubahTO($q));
    $r->role(['admin'], 'DELETE', '/tryout/{id}', fn (Request $q) => $l->evaluasiController()->hapusTO($q));
    // Pengerjaan (peserta): mulai → jawab per soal → selesai (dinilai server); hasil dapat dilihat staf pengampu
    $r->role(['peserta'], 'POST', '/evaluasi/{id}/mulai', fn (Request $q) => $l->evaluasiController()->mulai($q));
    $r->login('GET', '/percobaan/{id}', fn (Request $q) => $l->evaluasiController()->percobaan($q));
    $r->role(['peserta'], 'PUT', '/percobaan/{id}/jawaban', fn (Request $q) => $l->evaluasiController()->jawab($q));
    $r->role(['peserta'], 'POST', '/percobaan/{id}/selesai', fn (Request $q) => $l->evaluasiController()->selesai($q));
    // Pemantauan (Admin & pengampu) dan alur belajar berurutan satu pertemuan (peserta)
    $r->role(['admin', 'pengajar'], 'GET', '/evaluasi/{id}/pemantauan', fn (Request $q) => $l->evaluasiController()->pemantauan($q));
    $r->role(['peserta'], 'GET', '/pertemuan/{id}/alur', fn (Request $q) => $l->evaluasiController()->alur($q));

    // ==== Milestone 6 — Tugas, pengumpulan & penilaian ====
    // Tugas: Admin & pengampu kelola; peserta melihat tugas kelasnya (bukan Draft) + pengumpulan miliknya
    $r->login('GET', '/tugas', fn (Request $q) => $l->tugasController()->daftar($q));
    $r->login('GET', '/tugas/{id}', fn (Request $q) => $l->tugasController()->detail($q));
    $r->role(['admin', 'pengajar'], 'POST', '/tugas', fn (Request $q) => $l->tugasController()->tambah($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/tugas/{id}', fn (Request $q) => $l->tugasController()->ubah($q));
    $r->role(['admin', 'pengajar'], 'DELETE', '/tugas/{id}', fn (Request $q) => $l->tugasController()->hapus($q));
    // Pengumpulan (peserta): unggah file jawaban (multipart) → kumpulkan (ketik / upload); boleh kirim ulang sebelum dinilai
    $r->role(['peserta'], 'POST', '/tugas/{id}/berkas', fn (Request $q) => $l->tugasController()->unggahJawaban($q));
    $r->role(['peserta'], 'POST', '/tugas/{id}/kumpul', fn (Request $q) => $l->tugasController()->kumpul($q));
    // Pengumpulan & penilaian (Admin & pengampu kelas tugasnya)
    $r->role(['admin', 'pengajar'], 'GET', '/tugas/{id}/pengumpulan', fn (Request $q) => $l->tugasController()->pengumpulan($q));
    $r->role(['admin', 'pengajar'], 'PUT', '/pengumpulan/{id}/nilai', fn (Request $q) => $l->tugasController()->nilai($q));

    // ==== Milestone 7 — Rekap nilai & dashboard ====
    // Rekap nilai: Admin semua kelas; Pengajar kelas yang diampu. Peserta hanya nilainya sendiri (/nilai-saya).
    $r->role(['admin', 'pengajar'], 'GET', '/rekap-nilai', fn (Request $q) => $l->laporanController()->rekap($q));
    $r->role(['peserta'], 'GET', '/nilai-saya', fn (Request $q) => $l->laporanController()->nilaiSaya($q));
    // Dashboard: isi sesuai role pengguna yang login
    $r->login('GET', '/dashboard', fn (Request $q) => $l->laporanController()->dashboard($q));
};
