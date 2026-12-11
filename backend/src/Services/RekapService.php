<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Repositories\RekapRepository;

/**
 * Rekap nilai (Milestone 7) — sama dengan getNilaiEfektif(), hitungNilaiAkhir(), getBarisRekap(), getRingkasanRekap()
 * dan initNilaiSayaPage() di assets/js/script.js:
 *
 *   - Komponen (dari v_rekap_nilai): Tugas = rata-rata nilai tugas yang dinilai, Kuis = rata-rata skor kuis selesai,
 *     PTS/PAS = skor TO; dibulatkan ke bilangan bulat. Komponen tanpa hasil memakai nilai dasar (tabel nilai).
 *     Item yang dihapus lunak TIDAK dihitung (keputusan pemilik, sama dengan frontend); riwayatnya tetap tersimpan.
 *   - Nilai Akhir = 20% Tugas + 20% Kuis + 30% TO PTS + 30% TO PAS, 1 desimal, HANYA bila keempat komponen ada.
 *   - Pembulatan memakai aturan JavaScript Math.round pada bilangan pecahan (bulatkan()), dihitung di PHP agar hasilnya
 *     sama persis dengan frontend (ROUND() DECIMAL di SQL dapat berbeda pada nilai batas).
 */
final class RekapService
{
    public const KOMPONEN = ['tugas', 'kuis', 'pts', 'pas'];
    public const BOBOT = ['tugas' => 0.2, 'kuis' => 0.2, 'pts' => 0.3, 'pas' => 0.3];
    public const STATUS = ['lengkap' => 'Lengkap', 'belum_lengkap' => 'Belum lengkap', 'belum' => 'Belum dinilai'];
    private const MAKS_TEKS = 100;

    public function __construct(
        private readonly RekapRepository $rekap,
        private readonly KelasRepository $kelas,
        private readonly PesertaRepository $peserta,
        private readonly AksesService $akses
    ) {
    }

    /**
     * GET /rekap-nilai?kelasId=&mapel=&cari= — Admin semua kelas; Pengajar kelas yang diampu (kelas lain → 403).
     * Hasil: { baris, ringkasan, bobot }.
     */
    public function daftar(array $user, Request $r): array
    {
        $kelasId = null;
        $v = $r->query('kelasId');
        if ($v !== null && $v !== '') {
            if (!preg_match('/^\d{1,10}$/', $v)) {
                throw HttpException::validasi(['kelasId' => 'Filter tidak valid.']);
            }
            $kelasId = (int) $v;
        }
        $mapel = trim((string) ($r->query('mapel') ?? ''));
        $cari = trim((string) ($r->query('cari') ?? ''));
        $errors = [];
        foreach (['mapel' => $mapel, 'cari' => $cari] as $k => $isi) {
            if (mb_strlen($isi) > self::MAKS_TEKS) {
                $errors[$k] = 'Filter tidak valid.';
            }
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }

        $filter = [];
        if ($kelasId !== null) {
            $this->akses->pastikanKelas($user, $kelasId);
            $filter['kelas'] = $kelasId;
        }
        if ($user['role'] === 'pengajar') {
            $filter['kelasIds'] = array_map(fn ($k) => (int) $k['id'], $this->kelas->daftar(['pengajar' => (int) $user['pengajar_id']]));
        }
        $kata = mb_strtolower($cari);
        $baris = [];
        foreach ($this->rekap->baris($filter) as $b) {
            if ($mapel !== '' && $b['mapel'] !== $mapel) {
                continue;
            }
            if ($kata !== '' && !str_contains(mb_strtolower($b['nama']), $kata) && !str_contains((string) $b['nis'], $kata)) {
                continue;
            }
            $baris[] = $this->formatBaris($b);
        }
        return ['baris' => $baris, 'ringkasan' => self::ringkasan($baris), 'bobot' => self::bobotPersen()];
    }

    /**
     * GET /nilai-saya (Peserta) — nilai efektif di kelas aktifnya + riwayat nilai kuis/TO/tugas miliknya sendiri.
     * Peserta tanpa kelas: kelas null, nilai null (frontend menampilkan keadaan kosong).
     */
    public function saya(array $user): array
    {
        $p = $user['peserta_id'] !== null ? $this->peserta->cari((int) $user['peserta_id']) : null;
        $hasil = ['peserta' => $p ? ['id' => (int) $p['id'], 'nis' => $p['nis'], 'nama' => $p['nama']] : null, 'kelas' => null,
            'nilai' => null, 'akhir' => null, 'status' => self::STATUS['belum'], 'jumlahHasil' => array_fill_keys(self::KOMPONEN, 0),
            'riwayat' => [], 'bobot' => self::bobotPersen()];
        if (!$p || $p['kelas_id'] === null) {
            return $hasil;
        }
        $kelasId = (int) $p['kelas_id'];
        $k = $this->kelas->cari($kelasId);
        $hasil['kelas'] = $k ? ['id' => $kelasId, 'nama' => $k['nama'], 'mapel' => $k['mapel']] : null;
        $rows = $this->rekap->baris(['peserta' => (int) $p['id'], 'kelas' => $kelasId]);
        if ($rows) {
            $f = $this->formatBaris($rows[0]);
            $hasil['nilai'] = $f['nilai'];
            $hasil['akhir'] = $f['akhir'];
            $hasil['status'] = $f['status'];
            $hasil['jumlahHasil'] = $f['jumlahHasil'];
        }
        $hasil['riwayat'] = array_map(fn ($h) => [
            'jenis'   => $h['jenis'],
            'jenisTO' => $h['jenis_to'],
            'itemId'  => (int) $h['item_id'],
            'judul'   => $h['judul'],
            'waktu'   => $h['waktu'],
            'nilai'   => (int) $h['nilai'],
            'catatan' => $h['jenis'] === 'tugas' ? (string) ($h['catatan'] ?? '') : null,
        ], $this->rekap->riwayat((int) $p['id'], $kelasId));
        return $hasil;
    }

    /** Nilai efektif + nilai akhir seorang peserta di kelasnya (dipakai Dashboard Peserta). */
    public function nilaiPeserta(int $pesertaId, int $kelasId): array
    {
        $rows = $this->rekap->baris(['peserta' => $pesertaId, 'kelas' => $kelasId]);
        if (!$rows) {
            return ['nilai' => null, 'akhir' => null, 'status' => self::STATUS['belum']];
        }
        $f = $this->formatBaris($rows[0]);
        return ['nilai' => $f['nilai'], 'akhir' => $f['akhir'], 'status' => $f['status']];
    }

    // ---------------------------------------------------------------- perhitungan (sama dengan frontend)

    private function formatBaris(array $b): array
    {
        $nilai = ['sumber' => []];
        $jumlah = [];
        foreach (self::KOMPONEN as $k) {
            $angka = $b["nilai_{$k}"] === null ? null : self::angka($b["nilai_{$k}"]);
            $jumlah[$k] = (int) $b["jumlah_{$k}"];
            $nilai[$k] = $angka;
            $nilai['sumber'][$k] = $jumlah[$k] > 0 ? 'hasil' : ($b['dasar_id'] !== null ? 'awal' : null);
        }
        $semuaKosong = !array_filter(self::KOMPONEN, fn ($k) => $nilai[$k] !== null);
        if ($semuaKosong) {
            $nilai = null;
        } else {
            $nilai['lengkap'] = !array_filter(self::KOMPONEN, fn ($k) => $nilai[$k] === null);
        }
        $akhir = $nilai !== null && $nilai['lengkap'] ? self::nilaiAkhir($nilai) : null;
        return [
            'peserta'     => ['id' => (int) $b['peserta_id'], 'nis' => $b['nis'], 'nama' => $b['nama']],
            'kelas'       => ['id' => (int) $b['kelas_id'], 'nama' => $b['kelas_nama'], 'mapel' => $b['mapel'], 'pengajar' => $b['pengajar_nama'] ?? 'Belum ditentukan'],
            'nilai'       => $nilai,
            'akhir'       => $akhir,
            'status'      => $akhir !== null ? self::STATUS['lengkap'] : ($nilai !== null ? self::STATUS['belum_lengkap'] : self::STATUS['belum']),
            'jumlahHasil' => $jumlah,
        ];
    }

    /** hitungNilaiAkhir(): bulatkan(t×0,2 + k×0,2 + pts×0,3 + pas×0,3), urutan penjumlahan sama dengan frontend. */
    public static function nilaiAkhir(array $n): float
    {
        return self::bulatkan($n['tugas'] * self::BOBOT['tugas'] + $n['kuis'] * self::BOBOT['kuis'] + $n['pts'] * self::BOBOT['pts'] + $n['pas'] * self::BOBOT['pas']);
    }

    /**
     * getRingkasanRekap(): rata-rata komponen & nilai akhir dari baris yang nilainya LENGKAP (1 desimal);
     * tertinggi/terendah dari urutan nilai akhir menurun (urutan stabil, sama dengan Array.prototype.sort).
     */
    public static function ringkasan(array $baris): array
    {
        $dinilai = array_values(array_filter($baris, fn ($b) => $b['akhir'] !== null));
        $n = count($dinilai);
        $rata = function (callable $ambil) use ($dinilai, $n): ?float {
            if (!$n) {
                return null;
            }
            $jumlah = 0;
            foreach ($dinilai as $b) {
                $jumlah += $ambil($b);
            }
            return self::bulatkan($jumlah / $n);
        };
        $urut = $dinilai;
        usort($urut, fn ($a, $b) => $b['akhir'] <=> $a['akhir']);
        $ringkas = fn (?array $b) => $b ? ['pesertaId' => $b['peserta']['id'], 'nama' => $b['peserta']['nama'], 'nis' => $b['peserta']['nis'],
            'kelasId' => $b['kelas']['id'], 'akhir' => $b['akhir']] : null;
        $rataRata = [];
        foreach (self::KOMPONEN as $k) {
            $rataRata[$k] = $rata(fn ($b) => $b['nilai'][$k]);
        }
        $rataRata['akhir'] = $rata(fn ($b) => $b['akhir']);
        return [
            'jumlah'       => count($baris),
            'dinilai'      => $n,
            'belumDinilai' => count($baris) - $n,
            'rataRata'     => $rataRata,
            'tertinggi'    => $ringkas($urut[0] ?? null),
            'terendah'     => $ringkas($n ? $urut[$n - 1] : null),
        ];
    }

    /** bulatkan(angka, digit) frontend: Math.round(angka × 10^digit) / 10^digit. */
    public static function bulatkan(float|int $angka, int $digit = 1): float
    {
        $faktor = 10 ** $digit;
        return self::mathRound($angka * $faktor) / $faktor;
    }

    /** Math.round JavaScript: ke bilangan bulat terdekat; tepat setengah → ke arah +∞ (berbeda dengan round() PHP untuk negatif). */
    public static function mathRound(float|int $x): float
    {
        $bawah = floor($x);
        return $x - $bawah >= 0.5 ? $bawah + 1 : $bawah;
    }

    /** DECIMAL dari database → int bila bulat (88.00 → 88), selain itu float (88.5). */
    private static function angka(string|int|float $v): int|float
    {
        $f = (float) $v;
        return floor($f) === $f ? (int) $f : $f;
    }

    private static function bobotPersen(): array
    {
        return ['tugas' => 20, 'kuis' => 20, 'pts' => 30, 'pas' => 30];
    }
}
