<?php
/**
 * Pengujian struktur & aturan dellearn_db (Milestone 1).
 *
 * Jalankan:  C:\xampp\php\php.exe database\tests\uji_database.php
 *
 * AMAN: semua data uji (berawalan "UJI-") dibuat di dalam SATU transaksi yang di-ROLLBACK
 * di akhir, sehingga tidak ada data uji yang tertinggal dan data lain tidak tersentuh.
 * Catatan: nilai AUTO_INCREMENT tetap maju (sifat InnoDB) — tidak memengaruhi data.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

require __DIR__ . '/../../backend/config/database.php';

$lulus = 0;
$gagal = 0;

function cek(string $nama, bool $ok, string $info = ''): void
{
    global $lulus, $gagal;
    $ok ? $lulus++ : $gagal++;
    printf("  [%s] %s%s\n", $ok ? 'LULUS' : 'GAGAL', $nama, $info !== '' ? " — {$info}" : '');
}

/** Pernyataan SQL harus DITOLAK database (constraint/trigger). */
function harusDitolak(string $nama, callable $kerja, string $pola = ''): void
{
    try {
        $kerja();
        cek($nama, false, 'tidak ditolak');
    } catch (PDOException $e) {
        $pesan = $e->getMessage();
        $ok = $pola === '' || stripos($pesan, $pola) !== false;
        cek($nama, $ok, 'ditolak: ' . substr(preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d+ /', '', $pesan), 0, 90));
    }
}

$pdo = db();
$q = fn (string $sql, array $p = []) => (function () use ($pdo, $sql, $p) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
})();
$satu = fn (string $sql, array $p = []) => $q($sql, $p)->fetchColumn();
$id = fn () => (int) $pdo->lastInsertId();

echo "== 1. Database & koneksi PDO ==\n";
cek('Koneksi PDO (prepared statement asli)', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
cek('Database aktif = dellearn_db', $satu('SELECT DATABASE()') === 'dellearn_db');
cek('Charset database utf8mb4', $satu("SELECT default_character_set_name FROM information_schema.schemata WHERE schema_name = 'dellearn_db'") === 'utf8mb4');

echo "== 2. Tabel, PK, FK, index ==\n";
$wajib = ['users', 'mata_pelajaran', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'berkas', 'modul', 'modul_file',
    'evaluasi', 'tryout', 'soal', 'opsi_jawaban', 'evaluasi_soal', 'aktivitas_kategori', 'aktivitas_item', 'aktivitas_opsi',
    'percobaan', 'jawaban_peserta', 'jawaban_aktivitas', 'progres_modul', 'nilai', 'tugas', 'pengumpulan_tugas', 'penilaian_tugas', 'migrasi_peta_id',
    'login_percobaan'];   // + perubahan 003 (M8 Tahap 6f)
$ada = $q("SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_KEY_PAIR);
$kurang = array_diff($wajib, array_keys($ada));
cek('Semua 28 tabel ada', !$kurang && count($ada) === 28, $kurang ? 'kurang: ' . implode(', ', $kurang) : count($ada) . ' tabel');
cek('Semua tabel InnoDB', count(array_filter($ada, fn ($e) => $e !== 'InnoDB')) === 0);
$tanpaPk = $q("SELECT t.table_name FROM information_schema.tables t LEFT JOIN information_schema.table_constraints c
    ON c.table_schema = t.table_schema AND c.table_name = t.table_name AND c.constraint_type = 'PRIMARY KEY'
    WHERE t.table_schema = DATABASE() AND t.table_type = 'BASE TABLE' AND c.constraint_name IS NULL")->fetchAll(PDO::FETCH_COLUMN);
cek('Setiap tabel punya PRIMARY KEY', !$tanpaPk, $tanpaPk ? implode(', ', $tanpaPk) : '28/28');
$fk = (int) $satu("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()");
cek('Foreign key terdaftar', $fk >= 50, "{$fk} foreign key");
// Setiap kolom FK harus diawali sebuah index (InnoDB membuatnya otomatis bila tidak ada)
$fkTanpaIndex = $q("SELECT k.table_name, k.column_name FROM information_schema.key_column_usage k
    WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL AND k.ordinal_position = 1
    AND NOT EXISTS (SELECT 1 FROM information_schema.statistics s WHERE s.table_schema = k.table_schema
        AND s.table_name = k.table_name AND s.column_name = k.column_name AND s.seq_in_index = 1)")->fetchAll();
cek('Setiap kolom relasi ter-index', !$fkTanpaIndex, $fkTanpaIndex ? json_encode($fkTanpaIndex) : '');
$view = $q("SELECT table_name FROM information_schema.views WHERE table_schema = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
cek('View v_rekap_nilai & v_percobaan_terbaik', count(array_intersect(['v_rekap_nilai', 'v_percobaan_terbaik'], $view)) === 2);
$trigger = (int) $satu("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()");
if ($trigger === 0) {
    // User aplikasi sengaja tanpa hak TRIGGER → daftar trigger tidak terlihat; perilakunya diuji di bagian 6
    echo "  [INFO ] Daftar trigger tidak terlihat oleh user aplikasi (tanpa hak TRIGGER); perilaku trigger diuji di bagian 6\n";
} else {
    cek('Trigger pelindung riwayat', $trigger === 10, "{$trigger} trigger");
}

echo "== 3. Seed ==\n";
$jmlMapel = (int) $satu('SELECT COUNT(*) FROM mata_pelajaran');
$jmlBank = (int) $satu('SELECT COUNT(*) FROM soal WHERE ref_bank IS NOT NULL AND kelas_id IS NULL');
cek('5 mata pelajaran', $jmlMapel === 5);
cek('Bank soal 600 soal, tiap soal tepat 1 kunci', $jmlBank === 600
    && (int) $satu('SELECT COUNT(*) FROM (SELECT soal_id FROM opsi_jawaban GROUP BY soal_id HAVING SUM(is_benar) <> 1) z') === 0);

// Jumlah baris sebelum uji (dibandingkan lagi setelah rollback)
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($wajib, $wajib));
$sebelum = $hitung();

echo "== 4. CRUD dengan data uji (transaksi, di-rollback) ==\n";
$pdo->beginTransaction();
try {
    // INSERT
    $q('INSERT INTO users (username, email, password_hash, role, nama) VALUES (:u, :e, :h, :r, :n)',
        ['u' => 'uji-pengajar', 'e' => 'uji-pengajar@uji.invalid', 'h' => password_hash('UJI-sandi-dummy', PASSWORD_DEFAULT), 'r' => 'pengajar', 'n' => 'UJI Pengajar']);
    $userId = $id();
    $hash = $satu('SELECT password_hash FROM users WHERE id = ?', [$userId]);
    cek('INSERT users + password_hash (bukan teks biasa)', $hash !== 'UJI-sandi-dummy' && password_verify('UJI-sandi-dummy', $hash) && !password_verify('salah', $hash));

    $q("INSERT INTO pengajar (user_id, kode, nama, nip, email, mata_pelajaran_id) VALUES (?, 'UJI-01', 'UJI Pengajar', '19880412 201201 1 999', 'uji-pengajar@uji.invalid', 1)", [$userId]);
    $pengajarId = $id();
    $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, pengajar_id, kapasitas) VALUES ('M8', 'UJI Kelas A', 1, 8, ?, 2)", [$pengajarId]);
    $kelasA = $id();
    $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, pengajar_id, kapasitas) VALUES ('M8', 'UJI Kelas B', 1, 8, ?, 2)", [$pengajarId]);
    $kelasB = $id();
    $q("INSERT INTO peserta (nis, nama, email) VALUES ('UJI-0001', 'UJI Peserta 1', 'uji1@uji.invalid')");
    $peserta1 = $id();
    $q("INSERT INTO peserta (nis, nama, email) VALUES ('UJI-0002', 'UJI Peserta 2', 'uji2@uji.invalid')");
    $peserta2 = $id();
    $q('INSERT INTO kelas_peserta (kelas_id, peserta_id) VALUES (?, ?), (?, ?)', [$kelasA, $peserta1, $kelasA, $peserta2]);
    $q("INSERT INTO pertemuan (kelas_id, nomor, judul, tanggal, komponen_siap) VALUES (?, 1, 'UJI Pertemuan 1', '2026-09-05', 'pretest,modul')", [$kelasA]);
    $pertemuan1 = $id();
    cek('INSERT pengajar, kelas, peserta, kelas_peserta, pertemuan', $pertemuan1 > 0);

    // SELECT dengan JOIN
    $baris = $q('SELECT k.nama, mp.nama AS mapel, pg.nama AS pengajar, COUNT(kp.id) AS peserta
        FROM kelas k JOIN mata_pelajaran mp ON mp.id = k.mata_pelajaran_id LEFT JOIN pengajar pg ON pg.id = k.pengajar_id
        LEFT JOIN kelas_peserta kp ON kp.kelas_id = k.id AND kp.status = \'Aktif\' WHERE k.id = ? GROUP BY k.id', [$kelasA])->fetch();
    cek('SELECT + JOIN kelas/mapel/pengajar/peserta', $baris['mapel'] === 'Matematika' && (int) $baris['peserta'] === 2, json_encode($baris, JSON_UNESCAPED_UNICODE));
    cek('SET komponen_siap terbaca', $satu('SELECT FIND_IN_SET(\'modul\', komponen_siap) > 0 FROM pertemuan WHERE id = ?', [$pertemuan1]) == 1);

    // UPDATE
    $q("UPDATE kelas SET keterangan = 'UJI diubah', kapasitas = 3 WHERE id = ?", [$kelasA]);
    cek('UPDATE kelas', $satu('SELECT kapasitas FROM kelas WHERE id = ?', [$kelasA]) == 3);

    // DELETE data uji yang aman (peserta tanpa relasi)
    $q("INSERT INTO peserta (nis, nama, email) VALUES ('UJI-HAPUS', 'UJI Dihapus', 'uji-hapus@uji.invalid')");
    $hapusId = $id();
    $q('DELETE FROM peserta WHERE id = ? AND nis = \'UJI-HAPUS\'', [$hapusId]);
    cek('DELETE data uji tanpa relasi', (int) $satu('SELECT COUNT(*) FROM peserta WHERE id = ?', [$hapusId]) === 0);

    echo "== 5. Constraint & relasi ==\n";
    harusDitolak('UNIQUE email users', fn () => $q("INSERT INTO users (email, password_hash, role, nama) VALUES ('UJI-PENGAJAR@uji.invalid', ?, 'admin', 'x')", [str_repeat('x', 60)]), 'Duplicate');
    harusDitolak('CHECK password harus hash (bukan teks pendek)', fn () => $q("INSERT INTO users (email, password_hash, role, nama) VALUES ('uji-x@uji.invalid', 'admin123', 'admin', 'x')"), 'chk_users_hash');
    harusDitolak('CHECK tingkat kelas 7–9', fn () => $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, kapasitas) VALUES ('M6', 'UJI Kelas 6', 1, 6, 10)"), 'chk_kelas_tingkat');
    harusDitolak('CHECK kapasitas > 0', fn () => $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, kapasitas) VALUES ('M8', 'UJI Kelas 0', 1, 8, 0)"), 'chk_kelas_kapasitas');
    harusDitolak('CHECK NIP 18 digit', fn () => $q("INSERT INTO pengajar (kode, nama, nip, email, mata_pelajaran_id) VALUES ('UJI-02', 'UJI P2', '123', 'p2@uji.invalid', 1)"), 'chk_pengajar_nip');
    harusDitolak('FK mapel tidak dikenal', fn () => $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, kapasitas) VALUES ('X8', 'UJI Kelas X', 99, 8, 10)"), 'foreign key');
    harusDitolak('UNIQUE nama kelas (tidak membedakan huruf besar/kecil)', fn () => $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, kapasitas) VALUES ('M8', 'uji kelas a', 1, 8, 10)"), 'Duplicate');
    harusDitolak('Peserta hanya boleh 1 kelas aktif', fn () => $q('INSERT INTO kelas_peserta (kelas_id, peserta_id) VALUES (?, ?)', [$kelasB, $peserta1]), 'uq_kp_satu_kelas_aktif');
    // Pindah kelas: riwayat lama ditutup, lalu kelas baru aktif
    $q("UPDATE kelas_peserta SET status = 'Keluar', keluar_pada = NOW() WHERE peserta_id = ? AND status = 'Aktif'", [$peserta1]);
    $q('INSERT INTO kelas_peserta (kelas_id, peserta_id) VALUES (?, ?)', [$kelasB, $peserta1]);
    cek('Pindah kelas menyimpan riwayat (Keluar + Aktif)', (int) $satu('SELECT COUNT(*) FROM kelas_peserta WHERE peserta_id = ?', [$peserta1]) === 2);
    harusDitolak('UNIQUE nomor pertemuan per kelas', fn () => $q("INSERT INTO pertemuan (kelas_id, nomor, judul, tanggal) VALUES (?, 1, 'UJI dobel', '2026-09-12')", [$kelasA]), 'Duplicate');
    harusDitolak('FK RESTRICT: pengajar yang mengampu kelas tidak dapat dihapus', fn () => $q('DELETE FROM pengajar WHERE id = ?', [$pengajarId]), 'foreign key');
    harusDitolak('FK RESTRICT: kelas berisi pertemuan tidak dapat dihapus permanen', fn () => $q('DELETE FROM kelas WHERE id = ?', [$kelasA]), 'foreign key');

    // Soft delete: nama boleh dipakai lagi setelah data lama dihapus lunak
    $q("UPDATE kelas SET deleted_at = NOW() WHERE id = ?", [$kelasB]);
    $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, kapasitas) VALUES ('M8', 'UJI Kelas B', 1, 8, 5)");
    cek('Soft delete: nama kelas dapat dipakai ulang, data lama tetap ada', (int) $satu("SELECT COUNT(*) FROM kelas WHERE nama = 'UJI Kelas B'") === 2);

    // Modul + file; pertemuan dihapus → modul dilepas (SET NULL), tidak hilang
    $q("INSERT INTO berkas (nama_asli, path_simpan, mime, ukuran) VALUES ('uji.pdf', 'uji/uji.pdf', 'application/pdf', 1000)");
    $berkasId = $id();
    $q("INSERT INTO pertemuan (kelas_id, nomor, judul, tanggal) VALUES (?, 2, 'UJI Pertemuan 2', '2026-09-12')", [$kelasA]);
    $pertemuan2 = $id();
    $q("INSERT INTO modul (kelas_id, pertemuan_id, judul, deskripsi, format, status) VALUES (?, ?, 'UJI Modul PDF', 'Deskripsi modul uji.', 'Upload PDF', 'Aktif')", [$kelasA, $pertemuan2]);
    $modulId = $id();
    $q("INSERT INTO modul_file (modul_id, berkas_id, peran) VALUES (?, ?, 'pdf')", [$modulId, $berkasId]);
    $q('DELETE FROM pertemuan WHERE id = ?', [$pertemuan2]);
    cek('FK SET NULL: modul dilepas dari pertemuan yang dihapus', $satu('SELECT pertemuan_id FROM modul WHERE id = ?', [$modulId]) === null);
    harusDitolak('UNIQUE judul modul per kelas', fn () => $q("INSERT INTO modul (kelas_id, judul, deskripsi, format) VALUES (?, 'uji modul pdf', 'x x x x x x', 'Tulis Materi')", [$kelasA]), 'Duplicate');

    echo "== 6. Evaluasi, soal, percobaan, trigger ==\n";
    harusDitolak('CHECK status sesuai jenis (pretest tidak boleh Terjadwal)', fn () => $q("INSERT INTO evaluasi (kelas_id, jenis, judul, status) VALUES (?, 'pretest', 'UJI', 'Terjadwal')", [$kelasA]), 'chk_evaluasi_status');
    harusDitolak('CHECK aktivitas wajib punya tipe', fn () => $q("INSERT INTO evaluasi (kelas_id, jenis, judul) VALUES (?, 'aktivitas', 'UJI akt')", [$kelasA]), 'chk_evaluasi_tipe');
    harusDitolak('CHECK durasi Mini Challenge 30–300 detik', fn () => $q("INSERT INTO evaluasi (kelas_id, jenis, judul, aktivitas_tipe, durasi_detik) VALUES (?, 'aktivitas', 'UJI ch', 'challenge', 10)", [$kelasA]), 'chk_evaluasi_challenge');

    $q("INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, status, durasi_menit) VALUES (?, ?, 'kuis', 'UJI Kuis', 'Aktif', 10)", [$kelasA, $pertemuan1]);
    $kuisId = $id();
    harusDitolak('UNIQUE judul kuis per kelas', fn () => $q("INSERT INTO evaluasi (kelas_id, jenis, judul) VALUES (?, 'kuis', 'UJI KUIS')", [$kelasA]), 'Duplicate');
    $q("INSERT INTO soal (tipe, teks, pembahasan, kelas_id) VALUES ('pg', 'UJI 1 + 1 = …', 'Satu tambah satu.', ?)", [$kelasA]);
    $soalId = $id();
    $q("INSERT INTO opsi_jawaban (soal_id, urutan, teks, is_benar) VALUES (?, 1, '1', 0), (?, 2, '2', 1), (?, 3, '3', 0), (?, 4, '4', 0)", [$soalId, $soalId, $soalId, $soalId]);
    $opsiBenar = (int) $satu('SELECT id FROM opsi_jawaban WHERE soal_id = ? AND is_benar = 1', [$soalId]);
    $opsiBank = (int) $satu("SELECT o.id FROM opsi_jawaban o JOIN soal s ON s.id = o.soal_id WHERE s.ref_bank IS NOT NULL ORDER BY o.id LIMIT 1");
    $q('INSERT INTO evaluasi_soal (evaluasi_id, soal_id, urutan) VALUES (?, ?, 1)', [$kuisId, $soalId]);
    // Soal bank dipakai ulang di kuis yang sama tanpa disalin (banyak-ke-banyak)
    $soalBank = (int) $satu('SELECT id FROM soal WHERE ref_bank IS NOT NULL ORDER BY id LIMIT 1');
    $q('INSERT INTO evaluasi_soal (evaluasi_id, soal_id, urutan) VALUES (?, ?, 2)', [$kuisId, $soalBank]);
    cek('Soal bank dipakai ulang lewat evaluasi_soal', (int) $satu('SELECT COUNT(*) FROM evaluasi_soal WHERE evaluasi_id = ?', [$kuisId]) === 2);

    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, mulai, batas_menit) VALUES (?, ?, ?, NOW(), 10)", [$kuisId, $peserta2, $kelasA]);
    $percobaanId = $id();
    $q('INSERT INTO jawaban_peserta (percobaan_id, soal_id, urutan, opsi_id, is_benar, dijawab_pada) VALUES (?, ?, 1, ?, 1, NOW())', [$percobaanId, $soalId, $opsiBenar]);
    harusDitolak('FK komposit: pilihan harus milik soal yang dijawab', fn () => $q('INSERT INTO jawaban_peserta (percobaan_id, soal_id, urutan, opsi_id) VALUES (?, ?, 2, ?)', [$percobaanId, $soalBank, $opsiBenar]), 'foreign key');
    $q('INSERT INTO jawaban_peserta (percobaan_id, soal_id, urutan, opsi_id) VALUES (?, ?, 2, ?)', [$percobaanId, $soalBank, $opsiBank]);
    $q("UPDATE percobaan SET status = 'Selesai', selesai = NOW(), benar = 1, salah = 1, kosong = 0, total = 2, skor = 50 WHERE id = ?", [$percobaanId]);
    harusDitolak('Trigger: Kuis hanya 1 kali', fn () => $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, mulai) VALUES (?, ?, ?, 2, NOW())", [$kuisId, $peserta2, $kelasA]), 'satu kali');
    harusDitolak('Trigger: teks soal yang sudah dijawab tidak boleh diubah', fn () => $q("UPDATE soal SET teks = 'UJI diubah' WHERE id = ?", [$soalId]), 'versi soal baru');
    harusDitolak('Trigger: kunci jawaban yang sudah dijawab tidak boleh diubah', fn () => $q('UPDATE opsi_jawaban SET is_benar = 0 WHERE id = ?', [$opsiBenar]), 'tidak dapat diubah');
    harusDitolak('FK RESTRICT: soal yang dijawab tidak dapat dihapus', fn () => $q('DELETE FROM soal WHERE id = ?', [$soalId]), 'foreign key');
    $q('UPDATE soal SET deleted_at = NOW() WHERE id = ?', [$soalId]);
    cek('Soft delete soal yang sudah dijawab tetap boleh', $satu('SELECT deleted_at IS NOT NULL FROM soal WHERE id = ?', [$soalId]) == 1);
    harusDitolak('FK RESTRICT: evaluasi dengan percobaan tidak dapat dihapus permanen', fn () => $q('DELETE FROM evaluasi WHERE id = ?', [$kuisId]), 'foreign key');
    harusDitolak('FK RESTRICT: peserta dengan riwayat tidak dapat dihapus permanen', fn () => $q('DELETE FROM peserta WHERE id = ?', [$peserta2]), 'foreign key');

    // Latihan boleh diulang; skor terbaik dari v_percobaan_terbaik
    $q("INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, status, target_soal) VALUES (?, ?, 'latihan', 'UJI Latihan', 'Aktif', 10)", [$kelasA, $pertemuan1]);
    $latihanId = $id();
    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai, selesai, skor) VALUES (?, ?, ?, 1, 'Selesai', NOW(), NOW(), 90), (?, ?, ?, 2, 'Selesai', NOW(), NOW(), 70)",
        [$latihanId, $peserta2, $kelasA, $latihanId, $peserta2, $kelasA]);
    $terbaik = $q('SELECT jumlah_percobaan, skor_terbaik FROM v_percobaan_terbaik WHERE evaluasi_id = ? AND peserta_id = ?', [$latihanId, $peserta2])->fetch();
    cek('Latihan boleh diulang; riwayat 2 percobaan; skor terbaik 90', (int) $terbaik['jumlah_percobaan'] === 2 && (int) $terbaik['skor_terbaik'] === 90);
    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, mulai) VALUES (?, ?, ?, 3, NOW())", [$latihanId, $peserta2, $kelasA]);
    harusDitolak('Hanya 1 percobaan "Sedang dikerjakan" sekaligus', fn () => $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, mulai) VALUES (?, ?, ?, 4, NOW())", [$latihanId, $peserta2, $kelasA]), 'uq_percobaan_satu_aktif');
    harusDitolak('UNIQUE nomor percobaan per peserta per evaluasi', fn () => $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai, selesai) VALUES (?, ?, ?, 1, 'Selesai', NOW(), NOW())", [$latihanId, $peserta2, $kelasA]), 'uq_percobaan_ke');

    // Aktivitas drag & drop + jawaban per butir
    $q("INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, status, aktivitas_tipe, urutan) VALUES (?, ?, 'aktivitas', 'UJI Kelompokkan', 'Aktif', 'drag_drop', 1)", [$kelasA, $pertemuan1]);
    $aktId = $id();
    $q("INSERT INTO aktivitas_kategori (evaluasi_id, urutan, nama) VALUES (?, 1, 'Ganjil'), (?, 2, 'Genap')", [$aktId, $aktId]);
    $katGanjil = (int) $satu("SELECT id FROM aktivitas_kategori WHERE evaluasi_id = ? AND urutan = 1", [$aktId]);
    $katGenap = (int) $satu("SELECT id FROM aktivitas_kategori WHERE evaluasi_id = ? AND urutan = 2", [$aktId]);
    $q("INSERT INTO aktivitas_item (evaluasi_id, urutan, teks, kategori_id) VALUES (?, 1, '1, 3, 5', ?), (?, 2, '2, 4, 6', ?)", [$aktId, $katGanjil, $aktId, $katGenap]);
    $item1 = (int) $satu('SELECT id FROM aktivitas_item WHERE evaluasi_id = ? AND urutan = 1', [$aktId]);
    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, status, mulai, selesai, benar, total, skor) VALUES (?, ?, ?, 'Selesai', NOW(), NOW(), 1, 2, 50)", [$aktId, $peserta2, $kelasA]);
    $pAkt = $id();
    $q('INSERT INTO jawaban_aktivitas (percobaan_id, item_id, jawaban_kategori_id, is_benar) VALUES (?, ?, ?, 1)', [$pAkt, $item1, $katGanjil]);
    cek('Jawaban aktivitas drag & drop tersimpan per butir', (int) $satu('SELECT COUNT(*) FROM jawaban_aktivitas WHERE percobaan_id = ?', [$pAkt]) === 1);
    harusDitolak('Trigger: butir aktivitas yang sudah dijawab tidak boleh diubah', fn () => $q("UPDATE aktivitas_item SET teks = 'UJI ubah' WHERE id = ?", [$item1]), 'butir baru');
    $q('UPDATE aktivitas_item SET deleted_at = NOW() WHERE id = ?', [$item1]);
    $q("INSERT INTO aktivitas_item (evaluasi_id, urutan, teks, kategori_id) VALUES (?, 1, '1, 3, 5, 7', ?)", [$aktId, $katGanjil]);
    cek('Versi baru butir aktivitas (soft delete + butir baru, urutan sama)', (int) $satu('SELECT COUNT(*) FROM aktivitas_item WHERE evaluasi_id = ? AND urutan = 1', [$aktId]) === 2);
    // CASCADE: menghapus percobaan menghapus rincian jawabannya
    $q('DELETE FROM percobaan WHERE id = ?', [$pAkt]);
    cek('FK CASCADE: rincian jawaban ikut terhapus bersama percobaannya', (int) $satu('SELECT COUNT(*) FROM jawaban_aktivitas WHERE percobaan_id = ?', [$pAkt]) === 0);

    // Try Out
    $q("INSERT INTO evaluasi (kelas_id, jenis, judul, status, durasi_menit, target_soal) VALUES (?, 'tryout', 'UJI TO PTS', 'Terjadwal', 90, 30)", [$kelasA]);
    $toId = $id();
    $q("INSERT INTO tryout (evaluasi_id, kelas_id, jenis, tanggal, waktu, dari_pertemuan, sampai_pertemuan) VALUES (?, ?, 'PTS', '2026-10-23', '08:00', 1, 6)", [$toId, $kelasA]);
    harusDitolak('FK komposit: kelas TO harus sama dengan kelas evaluasinya', function () use ($q, $id, $kelasA, $kelasB) {
        $q("INSERT INTO evaluasi (kelas_id, jenis, judul, status) VALUES (?, 'tryout', 'UJI TO salah', 'Draft')", [$kelasA]);
        $q("INSERT INTO tryout (evaluasi_id, kelas_id, jenis, tanggal, waktu, dari_pertemuan, sampai_pertemuan) VALUES (?, ?, 'PAS', '2026-12-18', '08:00', 7, 12)", [$id(), $kelasB]);
    }, 'foreign key');
    harusDitolak('UNIQUE satu TO PTS per kelas', function () use ($q, $id, $kelasA) {
        $q("INSERT INTO evaluasi (kelas_id, jenis, judul, status) VALUES (?, 'tryout', 'UJI TO PTS 2', 'Draft')", [$kelasA]);
        $q("INSERT INTO tryout (evaluasi_id, kelas_id, jenis, tanggal, waktu, dari_pertemuan, sampai_pertemuan) VALUES (?, ?, 'PTS', '2026-10-24', '08:00', 1, 6)", [$id(), $kelasA]);
    }, 'Duplicate');
    harusDitolak('CHECK TO tidak terikat pertemuan', fn () => $q("INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, status) VALUES (?, ?, 'tryout', 'UJI TO p', 'Draft')", [$kelasA, $pertemuan1]), 'chk_evaluasi_to_tanpa_pertemuan');
    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, status, mulai, selesai, skor) VALUES (?, ?, ?, 'Selesai', NOW(), NOW(), 80)", [$toId, $peserta2, $kelasA]);

    echo "== 7. Tugas, penilaian, nilai, rekap ==\n";
    $q("INSERT INTO tugas (kelas_id, pertemuan_id, judul, soal, metode, deadline, status) VALUES (?, ?, 'UJI Tugas', 'Kerjakan.', 'keduanya', '2026-09-11 23:59:00', 'Aktif')", [$kelasA, $pertemuan1]);
    $tugasId = $id();
    harusDitolak('CHECK pengumpulan upload wajib punya file', fn () => $q("INSERT INTO pengumpulan_tugas (tugas_id, peserta_id, kelas_id, metode, dikumpulkan_pada) VALUES (?, ?, ?, 'upload', NOW())", [$tugasId, $peserta2, $kelasA]), 'chk_pt_isi');
    $q("INSERT INTO pengumpulan_tugas (tugas_id, peserta_id, kelas_id, metode, teks, dikumpulkan_pada) VALUES (?, ?, ?, 'ketik', 'UJI jawaban tugas panjang.', NOW())", [$tugasId, $peserta2, $kelasA]);
    $pengumpulanId = $id();
    harusDitolak('UNIQUE satu pengumpulan per peserta per tugas', fn () => $q("INSERT INTO pengumpulan_tugas (tugas_id, peserta_id, kelas_id, metode, teks, dikumpulkan_pada) VALUES (?, ?, ?, 'ketik', 'dobel dobel dobel', NOW())", [$tugasId, $peserta2, $kelasA]), 'Duplicate');
    harusDitolak('CHECK nilai tugas 0–100', fn () => $q('INSERT INTO penilaian_tugas (pengumpulan_id, nilai, dinilai_pada) VALUES (?, 101, NOW())', [$pengumpulanId]), 'chk_pn_nilai');
    // Transaksi: penilaian + status pengumpulan berubah bersama
    $q('INSERT INTO penilaian_tugas (pengumpulan_id, nilai, catatan, dinilai_oleh, dinilai_pada) VALUES (?, 88, \'Bagus\', ?, NOW())', [$pengumpulanId, $userId]);
    $q("UPDATE pengumpulan_tugas SET status = 'Dinilai' WHERE id = ?", [$pengumpulanId]);
    $q('INSERT INTO nilai (peserta_id, kelas_id, nilai_tugas, nilai_kuis, nilai_pts, nilai_pas, sumber) VALUES (?, ?, 70, 70, 70, 90, \'manual\')', [$peserta2, $kelasA]);
    harusDitolak('CHECK nilai dasar 0–100', fn () => $q('INSERT INTO nilai (peserta_id, kelas_id, nilai_tugas) VALUES (?, ?, 150)', [$peserta1, $kelasA]), 'chk_nilai_rentang');
    $rekap = $q('SELECT * FROM v_rekap_nilai WHERE peserta_id = ? AND kelas_id = ?', [$peserta2, $kelasA])->fetch();
    // tugas 88 (hasil), kuis 50 (hasil), pts 80 (hasil), pas 90 (dasar) → 88*.2 + 50*.2 + 80*.3 + 90*.3 = 78.6
    cek('v_rekap_nilai: hasil nyata menggantikan nilai dasar; nilai akhir 20/20/30/30', (float) $rekap['nilai_tugas'] === 88.0 && (float) $rekap['nilai_kuis'] === 50.0
        && (float) $rekap['nilai_pts'] === 80.0 && (float) $rekap['nilai_pas'] === 90.0 && (float) $rekap['nilai_akhir'] === 78.6, json_encode($rekap));

    $q("INSERT INTO progres_modul (peserta_id, modul_id, status, dibuka_pada) VALUES (?, ?, 'Sedang dipelajari', NOW())", [$peserta2, $modulId]);
    harusDitolak('CHECK progres Selesai wajib punya waktu selesai', fn () => $q("UPDATE progres_modul SET status = 'Selesai' WHERE peserta_id = ? AND modul_id = ?", [$peserta2, $modulId]), 'chk_progres_selesai');
    harusDitolak('UNIQUE progres per peserta per modul', fn () => $q("INSERT INTO progres_modul (peserta_id, modul_id, dibuka_pada) VALUES (?, ?, NOW())", [$peserta2, $modulId]), 'Duplicate');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// Di luar transaksi: DDL memicu implicit commit, jadi hak akses diperiksa lewat SHOW GRANTS (tanpa mencoba DROP)
echo "== 8. Hak akses user aplikasi ==\n";
$grants = implode("\n", $q('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN));
$userSekarang = (string) $satu('SELECT CURRENT_USER()');
if (stripos($userSekarang, 'root@') === 0) {
    cek('Hak terbatas user aplikasi', false, 'koneksi memakai root — gunakan user aplikasi di backend/.env');
} else {
    cek('User aplikasi tanpa hak DROP/ALTER/CREATE/GRANT', !preg_match('/\b(ALL PRIVILEGES|DROP|ALTER|CREATE|GRANT OPTION|SUPER)\b/i', $grants), $userSekarang);
}
echo "== 9. Kebersihan data uji ==\n";
$sesudah = $hitung();
$beda = array_filter($wajib, fn ($t) => $sebelum[$t] !== $sesudah[$t]);
cek('Rollback: jumlah baris semua tabel kembali seperti sebelum uji', !$beda, $beda ? implode(', ', $beda) : '');
cek('Tidak ada data berawalan UJI- yang tertinggal', (int) $satu("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE 'uji%@uji.invalid') + (SELECT COUNT(*) FROM kelas WHERE nama LIKE 'UJI %') + (SELECT COUNT(*) FROM peserta WHERE nis LIKE 'UJI-%')") === 0);

printf("\nHASIL: %d lulus, %d gagal\n", $lulus, $gagal);
exit($gagal === 0 ? 0 : 1);
