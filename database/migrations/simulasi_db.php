<?php
/**
 * DelLearn — simulasi INSERT untuk dry-run migrasi (M8 Tahap 6).
 *
 * TIDAK ADA penulisan ke database. Setiap baris yang "akan disimpan" diperiksa di memori terhadap struktur
 * dellearn_db yang sebenarnya (dibaca dari information_schema saat dijalankan):
 *   - kolom harus ada; kolom NOT NULL tanpa default wajib diisi; tipe, panjang teks, rentang angka, ENUM/SET;
 *   - kolom generated & CHECK constraint dihitung oleh MariaDB lewat SELECT murni (tanpa tabel, tanpa tulis);
 *   - UNIQUE / PRIMARY KEY terhadap baris yang sudah ada di database + baris simulasi sebelumnya;
 *   - FOREIGN KEY terhadap baris di database + baris simulasi (urutan insert ikut diperiksa);
 *   - trigger BEFORE INSERT yang relevan: trg_percobaan_bi, trg_opsi_bi, trg_aopsi_bi.
 * ID AUTO_INCREMENT disimulasikan dari nilai AUTO_INCREMENT tabel saat ini.
 *
 * Batas simulasi (dilaporkan): perbandingan UNIQUE memakai huruf kecil + spasi akhir diabaikan (mendekati
 * collation utf8mb4_unicode_ci; beda aksen tidak disamakan).
 */

declare(strict_types=1);

final class SimulasiDb
{
    private PDO $pdo;
    /** @var array<string, array<string, array>> tabel → kolom → meta */
    private array $kolom = [];
    /** @var array<string, array<string, string[]>> tabel → nama indeks unik → kolom */
    private array $unik = [];
    /** @var array<string, array<string, array{kolom: string[], ref: string, refKolom: string[]}>> */
    private array $fk = [];
    /** @var array<string, array<string, string>> tabel → nama check → klausa */
    private array $cek = [];
    /** @var array<string, array<string, true>> "tabel|indeks" → kunci → true */
    private array $nilaiUnik = [];
    /** @var array<string, array<string, true>> "tabel|kolom,kolom" → kunci → true (target FK) */
    private array $nilaiRef = [];
    /** @var array<string, string[][]> tabel → daftar kelompok kolom yang dirujuk FK */
    private array $dirujuk = [];
    /** @var array<string, int> */
    private array $autoInc = [];
    /** @var array<string, array[]> tabel → baris simulasi lengkap */
    public array $baris = [];
    public array $stat = ['fkOk' => [], 'fkGagal' => [], 'unikGagal' => [], 'cekGagal' => [], 'kolomGagal' => [], 'triggerGagal' => []];
    /** @var string[] */
    public array $masalah = [];
    public string $sqlMode = '';
    private array $stmtEval = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $skema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->sqlMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $q = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH,
                NUMERIC_PRECISION, NUMERIC_SCALE, EXTRA, IS_GENERATED, GENERATION_EXPRESSION
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
        $q->execute([$skema]);
        $tabelDasar = $pdo->prepare("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'");
        $tabelDasar->execute([$skema]);
        foreach ($tabelDasar->fetchAll() as $t) {
            $this->autoInc[$t['TABLE_NAME']] = (int) ($t['AUTO_INCREMENT'] ?? 1);
            $this->kolom[$t['TABLE_NAME']] = [];
            $this->baris[$t['TABLE_NAME']] = [];
        }
        foreach ($q->fetchAll() as $c) {
            if (isset($this->kolom[$c['TABLE_NAME']])) {
                $this->kolom[$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c;
            }
        }
        $q = $pdo->prepare('SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX');
        $q->execute([$skema]);
        foreach ($q->fetchAll() as $r) {
            $this->unik[$r['TABLE_NAME']][$r['INDEX_NAME']][] = $r['COLUMN_NAME'];
        }
        $q = $pdo->prepare('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION');
        $q->execute([$skema]);
        foreach ($q->fetchAll() as $r) {
            $f = &$this->fk[$r['TABLE_NAME']][$r['CONSTRAINT_NAME']];
            $f['ref'] = $r['REFERENCED_TABLE_NAME'];
            $f['kolom'][] = $r['COLUMN_NAME'];
            $f['refKolom'][] = $r['REFERENCED_COLUMN_NAME'];
            unset($f);
        }
        $q = $pdo->prepare('SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?');
        $q->execute([$skema]);
        foreach ($q->fetchAll() as $r) {
            $this->cek[$r['TABLE_NAME']][$r['CONSTRAINT_NAME']] = $r['CHECK_CLAUSE'];
        }
        // Nilai yang sudah ada di database (SELECT saja): kunci unik & target FK
        foreach ($this->unik as $tabel => $daftar) {
            foreach ($daftar as $nama => $kol) {
                $this->nilaiUnik["{$tabel}|{$nama}"] = [];
                foreach ($this->pilih($tabel, $kol) as $r) {
                    if (($k = $this->kunci($r)) !== null) {
                        $this->nilaiUnik["{$tabel}|{$nama}"][$k] = true;
                    }
                }
            }
        }
        foreach ($this->fk as $daftar) {
            foreach ($daftar as $f) {
                $id = $f['ref'] . '|' . implode(',', $f['refKolom']);
                if (!isset($this->nilaiRef[$id])) {
                    $this->nilaiRef[$id] = [];
                    $this->dirujuk[$f['ref']][] = $f['refKolom'];
                    foreach ($this->pilih($f['ref'], $f['refKolom']) as $r) {
                        if (($k = $this->kunci($r)) !== null) {
                            $this->nilaiRef[$id][$k] = true;
                        }
                    }
                }
            }
        }
    }

    /** @return array[] */
    private function pilih(string $tabel, array $kol): array
    {
        $sql = 'SELECT ' . implode(',', array_map(fn ($c) => "`{$c}`", $kol)) . " FROM `{$tabel}`";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
    }

    /** Kunci pembanding (NULL di salah satu kolom → tidak dibandingkan, seperti UNIQUE MariaDB). */
    private function kunci(array $nilai): ?string
    {
        $bagian = [];
        foreach ($nilai as $v) {
            if ($v === null) {
                return null;
            }
            if (is_bool($v)) {
                $v = (int) $v;
            }
            if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+$/', $v))) {
                $bagian[] = (string) (0 + $v);
            } else {
                $bagian[] = mb_strtolower(rtrim((string) $v, ' '));
            }
        }
        return implode("\x1f", $bagian);
    }

    private function gagal(string $jenis, string $kunciStat, string $pesan): void
    {
        $this->stat[$jenis][$kunciStat] = ($this->stat[$jenis][$kunciStat] ?? 0) + 1;
        $this->masalah[] = $pesan;
    }

    /** Periksa tipe satu nilai terhadap meta kolom. Hasil: pesan galat atau null. */
    private function cekTipe(array $m, $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = $m['DATA_TYPE'];
        $unsigned = str_contains($m['COLUMN_TYPE'], 'unsigned');
        $rentang = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64];
        if (isset($rentang[$t])) {
            if (is_bool($v)) {
                $v = (int) $v;
            }
            if (!is_int($v) && !(is_string($v) && preg_match('/^-?\d+$/', $v))) {
                return 'bukan bilangan bulat';
            }
            $n = (int) $v;
            $bit = $rentang[$t];
            [$min, $max] = $unsigned ? [0, $bit === 64 ? PHP_INT_MAX : (2 ** $bit) - 1] : [-(2 ** ($bit - 1)), $bit === 64 ? PHP_INT_MAX : (2 ** ($bit - 1)) - 1];
            return $n < $min || $n > $max ? "di luar rentang {$m['COLUMN_TYPE']}" : null;
        }
        if ($t === 'decimal') {
            if (!is_numeric($v)) {
                return 'bukan angka';
            }
            $batas = 10 ** ((int) $m['NUMERIC_PRECISION'] - (int) $m['NUMERIC_SCALE']);
            return abs((float) $v) >= $batas || ($unsigned && (float) $v < 0) ? "di luar rentang {$m['COLUMN_TYPE']}" : null;
        }
        if (in_array($t, ['varchar', 'char'], true)) {
            return mb_strlen((string) $v) > (int) $m['CHARACTER_MAXIMUM_LENGTH'] ? "lebih dari {$m['CHARACTER_MAXIMUM_LENGTH']} karakter" : null;
        }
        if (in_array($t, ['tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return strlen((string) $v) > (int) $m['CHARACTER_MAXIMUM_LENGTH'] ? "lebih dari {$m['CHARACTER_MAXIMUM_LENGTH']} byte" : null;
        }
        if ($t === 'enum' || $t === 'set') {
            preg_match_all("/'((?:[^']|'')*)'/", $m['COLUMN_TYPE'], $mm);
            $boleh = array_map(fn ($x) => str_replace("''", "'", $x), $mm[1]);
            $isi = $t === 'set' ? ((string) $v === '' ? [] : explode(',', (string) $v)) : [(string) $v];
            foreach ($isi as $x) {
                if (!in_array($x, $boleh, true)) {
                    return "nilai \"{$x}\" tidak termasuk {$t}(" . implode(',', $boleh) . ')';
                }
            }
            return null;
        }
        if ($t === 'date') {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? null : 'format tanggal tidak valid';
        }
        if ($t === 'datetime' || $t === 'timestamp') {
            return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $v) ? null : 'format waktu tidak valid';
        }
        if ($t === 'time') {
            return preg_match('/^\d{2}:\d{2}:\d{2}$/', (string) $v) ? null : 'format jam tidak valid';
        }
        return null;
    }

    /**
     * Simulasikan INSERT satu baris. Hasil: ID baris (kolom id), atau 0 bila tabel tanpa kolom id.
     * Baris yang melanggar aturan tetap dicatat (agar relasi sesudahnya dapat diperiksa), dan masalahnya dilaporkan.
     */
    public function insert(string $tabel, array $baris): int
    {
        if (!isset($this->kolom[$tabel])) {
            $this->gagal('kolomGagal', $tabel, "{$tabel}: tabel tidak ada di database");
            return 0;
        }
        $meta = $this->kolom[$tabel];
        foreach (array_keys($baris) as $k) {
            if (!isset($meta[$k])) {
                $this->gagal('kolomGagal', "{$tabel}.{$k}", "{$tabel}: kolom {$k} tidak ada di database");
                unset($baris[$k]);
            }
        }
        // Susun baris lengkap: nilai diberikan / AUTO_INCREMENT / default (ekspresi SQL)
        $nilai = [];
        $ekspresiDefault = [];
        $generated = [];
        foreach ($meta as $k => $m) {
            if ($m['IS_GENERATED'] !== 'NEVER') {
                $generated[$k] = $m['GENERATION_EXPRESSION'];
                if (array_key_exists($k, $baris)) {
                    $this->gagal('kolomGagal', "{$tabel}.{$k}", "{$tabel}: kolom generated {$k} tidak boleh diisi");
                }
                continue;
            }
            if (array_key_exists($k, $baris)) {
                $v = is_bool($baris[$k]) ? (int) $baris[$k] : $baris[$k];
                if ($v === null && $m['IS_NULLABLE'] === 'NO' && !str_contains($m['EXTRA'], 'auto_increment')) {
                    $this->gagal('kolomGagal', "{$tabel}.{$k}", "{$tabel}: kolom {$k} NOT NULL diisi NULL");
                }
                if (($e = $this->cekTipe($m, $v)) !== null) {
                    $this->gagal('kolomGagal', "{$tabel}.{$k}", "{$tabel}.{$k}: {$e}");
                }
                $nilai[$k] = $v;
            } elseif (str_contains($m['EXTRA'], 'auto_increment')) {
                $nilai[$k] = null;   // diisi sesudah ini
            } elseif ($m['COLUMN_DEFAULT'] === null) {
                if ($m['IS_NULLABLE'] === 'NO') {
                    $this->gagal('kolomGagal', "{$tabel}.{$k}", "{$tabel}: kolom wajib {$k} tidak diisi (tanpa default)");
                }
                $nilai[$k] = null;
            } else {
                $ekspresiDefault[$k] = $m['COLUMN_DEFAULT'];
            }
        }
        foreach ($meta as $k => $m) {
            if (str_contains($m['EXTRA'], 'auto_increment')) {
                if ($nilai[$k] === null) {
                    $nilai[$k] = $this->autoInc[$tabel];
                }
                $this->autoInc[$tabel] = max($this->autoInc[$tabel], (int) $nilai[$k] + 1);
            }
        }
        // Default, kolom generated & CHECK dihitung MariaDB (SELECT tanpa tabel)
        $penuh = $nilai;
        $cek = $this->cek[$tabel] ?? [];
        if ($ekspresiDefault || $generated || $cek) {
            $dalam = [];
            $param = [];
            foreach ($nilai as $k => $v) {
                // Nilai diberi tipe kolom aslinya; tanpa ini MariaDB membandingkan dua kolom sebagai teks ('7' <= '12' salah)
                $dalam[] = $this->castKolom($meta[$k]) . " AS `{$k}`";
                $param[] = $v;
            }
            foreach ($ekspresiDefault as $k => $e) {
                $dalam[] = "({$e}) AS `{$k}`";
            }
            $luar = ['1 AS `_`'];
            foreach (array_keys($ekspresiDefault) as $k) {
                $luar[] = "t.`{$k}` AS `d_{$k}`";
            }
            foreach ($generated as $k => $e) {
                $luar[] = "({$e}) AS `g_{$k}`";
            }
            foreach ($cek as $n => $klausa) {
                $luar[] = "({$klausa}) AS `c_{$n}`";
            }
            $sql = 'SELECT ' . implode(', ', $luar) . ' FROM (SELECT ' . implode(', ', $dalam) . ') AS t';
            $st = $this->stmtEval[$sql] ??= $this->pdo->prepare($sql);
            $st->execute($param);
            $hasil = $st->fetch(PDO::FETCH_ASSOC);
            foreach (array_keys($ekspresiDefault) as $k) {
                $penuh[$k] = $hasil["d_{$k}"];
            }
            foreach (array_keys($generated) as $k) {
                $penuh[$k] = $hasil["g_{$k}"];
            }
            foreach (array_keys($cek) as $n) {
                if ($hasil["c_{$n}"] !== null && (int) $hasil["c_{$n}"] === 0) {
                    $this->gagal('cekGagal', "{$tabel}.{$n}", "{$tabel}: CHECK {$n} gagal (" . $this->ringkas($nilai) . ')');
                }
            }
        }
        // Trigger BEFORE INSERT
        if ($tabel === 'percobaan') {
            $ev = $this->cari('evaluasi', 'id', $penuh['evaluasi_id']);
            $ulang = $ev !== null ? (int) $ev['boleh_diulang'] : (int) $this->pdo->query('SELECT boleh_diulang FROM evaluasi WHERE id = ' . (int) $penuh['evaluasi_id'])->fetchColumn();
            if ($ulang === 0 && $this->ada('percobaan', ['peserta_id' => $penuh['peserta_id'], 'evaluasi_id' => $penuh['evaluasi_id']])) {
                $this->gagal('triggerGagal', 'trg_percobaan_bi', "percobaan #{$penuh['id']}: Pretest/Kuis/TO hanya dapat dikerjakan satu kali (peserta {$penuh['peserta_id']}, evaluasi {$penuh['evaluasi_id']})");
            }
        }
        if ($tabel === 'opsi_jawaban' && $this->ada('jawaban_peserta', ['soal_id' => $penuh['soal_id']])) {
            $this->gagal('triggerGagal', 'trg_opsi_bi', "opsi_jawaban: soal {$penuh['soal_id']} sudah dijawab, pilihan tidak dapat ditambah");
        }
        if ($tabel === 'aktivitas_opsi' && $this->ada('jawaban_aktivitas', ['item_id' => $penuh['item_id']])) {
            $this->gagal('triggerGagal', 'trg_aopsi_bi', "aktivitas_opsi: butir {$penuh['item_id']} sudah dijawab, pilihan tidak dapat ditambah");
        }
        // UNIQUE / PRIMARY KEY
        foreach ($this->unik[$tabel] ?? [] as $nama => $kol) {
            $k = $this->kunci(array_map(fn ($c) => $penuh[$c] ?? null, $kol));
            if ($k === null) {
                continue;
            }
            if (isset($this->nilaiUnik["{$tabel}|{$nama}"][$k])) {
                $this->gagal('unikGagal', "{$tabel}.{$nama}", "{$tabel}: duplikat pada {$nama} (" . implode(',', $kol) . ' = ' . str_replace("\x1f", ',', $k) . ')');
            } else {
                $this->nilaiUnik["{$tabel}|{$nama}"][$k] = true;
            }
        }
        // FOREIGN KEY
        foreach ($this->fk[$tabel] ?? [] as $nama => $f) {
            $k = $this->kunci(array_map(fn ($c) => $penuh[$c] ?? null, $f['kolom']));
            if ($k === null) {
                continue;
            }
            $id = $f['ref'] . '|' . implode(',', $f['refKolom']);
            if (isset($this->nilaiRef[$id][$k])) {
                $this->stat['fkOk'][$nama] = ($this->stat['fkOk'][$nama] ?? 0) + 1;
            } else {
                $this->gagal('fkGagal', $nama, "{$tabel}: relasi {$nama} gagal ({$tabel}." . implode(',', $f['kolom']) . " = {$k} tidak ada di {$f['ref']})");
            }
        }
        // Catat baris sebagai target relasi berikutnya
        foreach ($this->dirujuk[$tabel] ?? [] as $kol) {
            if (($k = $this->kunci(array_map(fn ($c) => $penuh[$c] ?? null, $kol))) !== null) {
                $this->nilaiRef[$tabel . '|' . implode(',', $kol)][$k] = true;
            }
        }
        $this->baris[$tabel][] = $penuh;
        return isset($penuh['id']) ? (int) $penuh['id'] : 0;
    }

    /** Placeholder dengan CAST sesuai tipe kolom (untuk evaluasi CHECK/generated lewat SELECT). */
    private function castKolom(array $m): string
    {
        $t = $m['DATA_TYPE'];
        if (in_array($t, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
            return str_contains($m['COLUMN_TYPE'], 'unsigned') ? 'CAST(? AS UNSIGNED)' : 'CAST(? AS SIGNED)';
        }
        if ($t === 'decimal') {
            return "CAST(? AS DECIMAL({$m['NUMERIC_PRECISION']},{$m['NUMERIC_SCALE']}))";
        }
        if ($t === 'date') {
            return 'CAST(? AS DATE)';
        }
        if ($t === 'datetime' || $t === 'timestamp') {
            return 'CAST(? AS DATETIME)';
        }
        if ($t === 'time') {
            return 'CAST(? AS TIME)';
        }
        return '?';
    }

    private function ringkas(array $nilai): string
    {
        $bagian = [];
        foreach ($nilai as $k => $v) {
            if (in_array($k, ['id', 'jenis', 'status', 'metode', 'evaluasi_id', 'peserta_id', 'mulai', 'selesai', 'tingkat', 'nip'], true)) {
                $bagian[] = "{$k}=" . ($v === null ? 'NULL' : mb_substr((string) $v, 0, 30));
            }
        }
        return implode(', ', $bagian);
    }

    /** Baris simulasi pertama dengan kolom = nilai */
    public function cari(string $tabel, string $kolom, $nilai): ?array
    {
        foreach ($this->baris[$tabel] ?? [] as $b) {
            if (($b[$kolom] ?? null) == $nilai) {
                return $b;
            }
        }
        return null;
    }

    private function ada(string $tabel, array $syarat): bool
    {
        foreach ($this->baris[$tabel] ?? [] as $b) {
            $cocok = true;
            foreach ($syarat as $k => $v) {
                if (($b[$k] ?? null) != $v) {
                    $cocok = false;
                    break;
                }
            }
            if ($cocok) {
                return true;
            }
        }
        return false;   // tabel data di database kosong (diperiksa importer sebelum simulasi)
    }

    /** ID pilihan jawaban hasil simulasi untuk soal tertentu, urut sesuai `urutan`. */
    public function opsiSoal(int $soalId): array
    {
        $daftar = array_values(array_filter($this->baris['opsi_jawaban'], fn ($o) => (int) $o['soal_id'] === $soalId));
        usort($daftar, fn ($a, $b) => (int) $a['urutan'] <=> (int) $b['urutan']);
        return array_map(fn ($o) => (int) $o['id'], $daftar);
    }

    /** Nilai AUTO_INCREMENT awal (sebelum simulasi) — untuk laporan. */
    public function autoIncSekarang(string $tabel): int
    {
        return $this->autoInc[$tabel];
    }
}
