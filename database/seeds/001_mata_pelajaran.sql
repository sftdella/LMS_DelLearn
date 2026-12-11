-- Seed referensi: 5 mata pelajaran DelLearn (sama dengan MAPEL_OPTIONS di assets/js/script.js).
-- Aman dijalankan ulang (tidak membuat duplikat, tidak menghapus apa pun).
-- Jalankan: C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 dellearn_db < database\seeds\001_mata_pelajaran.sql

SET NAMES utf8mb4;

INSERT INTO mata_pelajaran (id, kode, nama, ikon, urutan) VALUES
    (1, 'M', 'Matematika',       'calculator', 1),
    (2, 'B', 'Bahasa Inggris',   'language',   2),
    (3, 'I', 'IPA',              'flask',      3),
    (4, 'S', 'IPS',              'globe',      4),
    (5, 'D', 'Bahasa Indonesia', 'book',       5)
ON DUPLICATE KEY UPDATE
    nama = VALUES(nama), ikon = VALUES(ikon), urutan = VALUES(urutan);
