# Perencanaan Pengembangan Aplikasi Forward Promo Telegram Rajahemat

## 1. Latar belakang proyek

Rajahemat sudah memiliki bot toko dengan fitur broadcast untuk mengirim foto dan teks promosi kepada pelanggan. Untuk menjangkau calon pembeli di grup jual beli dan Lapak Promote (LPM), pemilik toko mengambil pesan broadcast yang diterima akun Telegram pribadinya, lalu meneruskannya secara manual ke grup-grup pilihan. Proses ini diulang untuk setiap promo, akun pengirim, dan grup tujuan.

Aplikasi ini mengotomatisasi tahap setelah broadcast. Pemilik memilih akun Telegram pribadi, menunjuk pesan promo dari chat akun tersebut dengan bot toko, lalu meneruskannya ke satu atau beberapa grup yang dipilih. Pengiriman bisa dijalankan saat itu juga atau dijadwalkan. Bot toko tetap menangani broadcast pelanggan. Pengiriman ke grup menggunakan sesi akun Telegram pribadi melalui Telegram API, tanpa akun bot pengirim.

### Cakupan versi pertama

| Masuk versi pertama | Pengembangan lanjutan |
| --- | --- |
| Beberapa akun pribadi dengan daftar grup terpisah | Menyiapkan pengiriman dari beberapa akun dalam satu layar |
| Satu pesan sumber berupa foto dan caption per pengiriman | Dukungan album dan jenis pesan lain |
| Pemilihan satu grup, beberapa grup, atau daftar bertag | Template pengiriman dan pengulangan jadwal |
| Kirim sekarang, jadwal sekali kirim dalam WIB, dan pembatalan | Analitik hasil promosi dan integrasi draft dengan bot toko |
| Riwayat dan hasil per grup | Pelaporan lintas kampanye |

Asumsi rancangan awal adalah satu pemilik dashboard, satu akun pengirim per pengiriman, dan setiap akun yang dipakai dapat mengakses salinan broadcast dari chat bot toko. Pemilik memilih grup yang memperbolehkan posting promo dengan cara yang digunakan aplikasi.

## 2. User Story

| ID | Sebagai pemilik Rajahemat, saya ingin… | Kriteria penerimaan |
| --- | --- | --- |
| US-01 | Menghubungkan beberapa akun Telegram pribadi. | Akun A dan B tampil dengan label dan status sesi masing-masing. Gangguan sesi A tidak mengubah sesi B. |
| US-02 | Menyimpan grup pilihan untuk setiap akun. | Setelah memilih A, saya dapat melihat dan memilih tujuan yang telah disimpan untuk A. Saya dapat menggunakan tag dan menonaktifkan tujuan. |
| US-03 | Mengambil pesan broadcast yang sudah jadi. | Setelah memilih akun, saya bisa melihat pesan foto dan caption dari chat bot toko, memilih satu, lalu memeriksa preview. |
| US-04 | Meneruskan promo dadakan ke satu atau beberapa grup. | Setelah saya konfirmasi, promo diteruskan dari akun yang dipilih dan hasilnya tercatat untuk setiap grup. |
| US-05 | Menjadwalkan promo ketika saya sedang offline. | Setelah Telegram menerima jadwal, dashboard menampilkan waktu WIB dan status **Terjadwal** untuk tiap tujuan yang berhasil didaftarkan. |
| US-06 | Membatalkan jadwal sebelum pesan dikirim. | Dashboard menampilkan hasil pembatalan per grup dan membedakannya dari pesan yang sudah terlanjur terkirim. |
| US-07 | Melihat grup mana yang berhasil atau gagal. | Saya dapat membuka riwayat dan melihat akun, grup, waktu, status, serta alasan jika pengiriman gagal atau belum dapat dipastikan. |

## 3. User Requirements

| ID | Kebutuhan pengguna | Prioritas |
| --- | --- | --- |
| UR-01 | Pemilik masuk ke dashboard privat dan mengelola akun pengguna Telegram miliknya. | Wajib |
| UR-02 | Pemilik memilih identitas akun pengirim untuk setiap pengiriman. | Wajib |
| UR-03 | Pemilik menyimpan, mencari, memberi tag, dan menonaktifkan grup secara terpisah untuk tiap akun. Grup forum dapat disimpan bersama topik promonya jika tersedia. | Wajib |
| UR-04 | Pemilik memilih broadcast dari chat dengan bot toko pada akun pengirim dan melihat preview foto serta caption. | Wajib |
| UR-05 | Pemilik dapat memilih satu tujuan, beberapa tujuan, atau daftar grup bertag, lalu mengoreksi pilihan sebelum konfirmasi. | Wajib |
| UR-06 | Pemilik dapat meneruskan sekarang atau menjadwalkan sekali kirim dengan input tanggal dan jam WIB. | Wajib |
| UR-07 | Pemilik melihat ringkasan akhir berisi akun pengirim, preview pesan, daftar tujuan, dan waktu kirim. | Wajib |
| UR-08 | Pemilik dapat meminta pembatalan jadwal dan memeriksa hasilnya per tujuan. | Wajib |
| UR-09 | Pemilik dapat melihat riwayat dan membuat percobaan ulang hanya untuk tujuan yang sudah dipastikan gagal, setelah meninjau penyebabnya. | Wajib |

## 4. Software Requirements

### 4.1 Persyaratan fungsional

| ID | Persyaratan | Kebutuhan terkait |
| --- | --- | --- |
| FR-01 | Aplikasi melakukan autentikasi dashboard. Layanan Telegram menyelesaikan login pengguna dan verifikasi Telegram sesuai permintaan, termasuk verifikasi dua langkah jika aktif. Aplikasi menyimpan identitas akun dan status koneksi. | UR-01, UR-02 |
| FR-02 | Sistem membaca daftar grup dari sesi terpilih dan mencatat tujuan dengan kunci akun, ID chat, dan ID topik bila ada. Grup bertag atau daftar yang tumpang tindih dihitung satu kali per tujuan. | UR-03, UR-05 |
| FR-03 | Sistem membaca pesan dari chat bot toko yang dikonfigurasi pada akun pengirim. Simpan referensi akun, chat sumber, dan ID pesan. Periksa kembali ketersediaan serta kemampuan forward sebelum pengiriman. Jika akun B belum menerima broadcast, pemilik memilih pesan sumber yang tersedia pada akun B setelah broadcast diterima. | UR-04 |
| FR-04 | Saat konfirmasi, sistem menyimpan tindakan pengiriman beserta daftar tujuan yang telah dipilih. Perubahan tag berikutnya tidak menambah tujuan pada pengiriman yang sudah dikonfirmasi. | UR-05, UR-07 |
| FR-05 | Worker meneruskan pesan melalui sesi akun yang dikonfirmasi, satu operasi per grup atau topik. Gunakan forward asli agar gambar, caption, format teks, dan atribusi mengikuti perilaku Telegram. Berhenti pada tujuan yang tidak dapat diakses atau ketika sumber diproteksi. | UR-02, UR-04, UR-06 |
| FR-06 | Untuk jadwal, ubah input WIB ke timestamp dan daftarkan pesan ke antrean terjadwal Telegram untuk tiap tujuan. Simpan ID pesan terjadwal yang dikonfirmasi. Jika pendaftaran gagal atau waktu sudah lewat sebelum terdaftar, tampilkan hasil dan minta pemilik memilih tindakan berikutnya. | UR-06, UR-09 |
| FR-07 | Sistem mengirim permintaan pembatalan untuk target terjadwal. Tampilkan **Dibatalkan** setelah hasilnya terkonfirmasi. Jika pengiriman dan pembatalan bertemu, ikuti bukti dari Telegram. | UR-08 |
| FR-08 | Sistem merekam peristiwa dan hasil secara terpisah per tujuan. Satu grup yang gagal tidak menggagalkan tujuan lain yang masih dapat dikerjakan. Batas pengiriman pada akun tersebut berlaku untuk pekerjaan terkait akun itu. | UR-09 |

Rujukan implementasi untuk forward asli, topik, dan penjadwalan dapat dilihat di [TDLib forwardMessages](https://core.telegram.org/tdlib/docs/classtd_1_1td__api_1_1forward_messages.html), [Telegram Scheduled Messages](https://core.telegram.org/api/scheduled-messages), dan [pembatalan pesan terjadwal](https://core.telegram.org/method/messages.deleteScheduledMessages).

### 4.2 Persyaratan nonfungsional

| Aspek | Ketentuan |
| --- | --- |
| Keamanan | Dashboard menggunakan HTTPS dan login privat. Database sesi TDLib dipisah per akun dan dienkripsi. Kunci enkripsi dan kredensial aplikasi disimpan di luar kode. OTP, kata sandi verifikasi Telegram, dan materi sesi dikecualikan dari log. |
| Keandalan | Simpan pengiriman dan daftar tujuan sebelum memanggil Telegram. Worker mengambil tugas secara atomik agar dua worker tidak memproses target yang sama. Konfirmasi yang dikirim ulang memakai kunci idempotensi yang sama. |
| Pemulihan | Setelah restart, pulihkan tugas yang belum diproses dan cocokkan tugas yang sedang berjalan dengan bukti dari Telegram. Jika hasil panggilan belum diketahui dan tidak bisa dipastikan, tandai **Perlu Dicek**. |
| Privasi | Dashboard hanya menampilkan percakapan sumber promo yang dikonfigurasi. Simpan referensi pesan dan metadata operasional. Bila preview foto memerlukan cache, gunakan penyimpanan privat dengan masa simpan terbatas. |
| Batas dan izin | Simpan aturan promo yang relevan pada data grup, seperti topik atau jam posting. Jika Telegram membatasi akun, tahan pekerjaan yang terdampak sesuai respons Telegram dan tampilkan alasannya. |
| Observabilitas | Catat ID pengiriman, akun, tujuan, waktu, perubahan status, dan kode kesalahan teknis yang sudah disanitasi. Tampilkan pesan yang dapat ditindaklanjuti di dashboard. |

Dokumentasi [otorisasi pengguna](https://core.telegram.org/api/auth), [penyimpanan terenkripsi TDLib](https://core.telegram.org/tdlib/), dan [ketentuan penggunaan Telegram API](https://core.telegram.org/api/obtaining_api_id) menjadi acuan integrasi.

### 4.3 Model data

| Entitas | Isi utama |
| --- | --- |
| Akun Telegram | ID pengguna Telegram, label akun, dan status sesi. Berkas sesi berada di penyimpanan layanan Telegram. |
| Grup tersimpan | Akun terkait, ID chat, ID topik opsional, nama tampilan, tag, status aktif, dan catatan aturan posting. |
| Pesan sumber | Akun, ID chat bot toko, ID pesan Telegram, waktu pesan, dan metadata preview seperlunya. |
| Pengiriman | ID pengiriman, akun, referensi pesan, mode sekarang atau terjadwal, waktu UTC, dan waktu konfirmasi. |
| Tujuan pengiriman | ID pengiriman, ID chat, ID topik opsional, nama tujuan saat dikonfirmasi, status, ID pesan terjadwal atau terkirim, dan informasi kesalahan. |
| Peristiwa pengiriman | ID tujuan, jenis peristiwa, status, waktu, dan referensi untuk pelacakan. |

Keunikan tujuan dalam satu pengiriman berlaku untuk pasangan chat dan topik, termasuk tujuan tanpa topik. Simpan ID Telegram dalam tipe yang mampu menampung bilangan 64-bit. Gunakan UTC untuk penyimpanan waktu dan zona `Asia/Jakarta` untuk penayangan.

## 5. Core Features

| Fitur | Ringkasan antarmuka |
| --- | --- |
| **Akun** | Hubungkan akun pribadi, beri label, dan lihat apakah akun siap digunakan atau perlu login ulang. |
| **Grup Tersimpan** | Pilih akun, cari grup, pilih topik bila ada, simpan tujuan dan tag, atau nonaktifkan tujuan. |
| **Buat Pengiriman** | Pilih akun, buka chat bot toko, pilih pesan foto dan caption, pilih tujuan, lalu lihat ringkasan sebelum konfirmasi. |
| **Jadwal** | Lihat promo yang sudah diterima oleh antrean Telegram, buka daftar tujuan, dan minta pembatalan per grup atau seluruh pengiriman. |
| **Riwayat** | Filter menurut akun dan status. Buka rincian tujuan yang terkirim, gagal, dibatalkan, atau masih perlu diperiksa. |

## 6. Alur kerja sistem

### 6.1 Persiapan dan pengiriman

1. Pemilik login ke dashboard, menghubungkan akun pribadi, lalu menyimpan tujuan untuk tiap akun. Pemilik memilih topik lapak jika grup menggunakan forum.
2. Pemilik menjalankan broadcast di bot toko. Di dashboard, pilih akun yang menerima promo dan pilih pesan dari chat bot toko pada akun itu.
3. Sistem menyiapkan preview dan daftar tujuan. Pemilik memilih satu grup, beberapa grup, atau tag tersimpan, kemudian meninjau daftar akhir.
4. Setelah konfirmasi, sistem menyimpan pengiriman dan membuat tugas per tujuan. Worker memeriksa sesi, sumber, serta tujuan, lalu meneruskan pesan segera atau meminta Telegram mendaftarkan jadwal.
5. Worker menyimpan hasil awal. Layanan Telegram memproses pembaruan status hingga dashboard dapat menampilkan hasil per grup.

### 6.2 Status per tujuan

| Status | Arti |
| --- | --- |
| **Menunggu** | Tujuan tercatat dan belum diproses worker. |
| **Diproses** | Layanan sedang menghubungi Telegram atau menunggu konfirmasi. |
| **Terjadwal** | Telegram mengonfirmasi pesan masuk antrean terjadwal untuk grup tersebut. |
| **Terkirim** | Telegram memberikan bukti bahwa pesan telah diterbitkan di grup. Status ini menunjukkan publikasi pesan. |
| **Gagal** | Ada penolakan atau kondisi gagal yang dapat dipastikan, seperti izin kirim dicabut atau pesan sumber dihapus sebelum diproses. |
| **Perlu Dicek** | Bukti belum cukup untuk memastikan hasil, misalnya koneksi terputus sesudah permintaan dikirim. |
| **Dibatalkan** | Tugas dihentikan sebelum diproses atau Telegram mengonfirmasi pembatalan jadwal. |

Jika aplikasi offline saat waktu kirim, jadwal yang telah diterima Telegram tetap berada di sisi Telegram. Ketika layanan terhubung kembali, sinkronkan status dari pembaruan Telegram serta antrean terjadwal. Hilangnya sebuah jadwal saja belum membuktikan pesan sudah terkirim. Jika tujuan dinonaktifkan setelah jadwal terdaftar, tampilkan jadwal yang masih aktif agar pemilik dapat meminta pembatalannya. [Pembaruan Telegram untuk jadwal yang dikirim atau dihapus](https://core.telegram.org/constructor/updateDeleteScheduledMessages).

### 6.3 Tahapan pengembangan dan pemeriksaan

| Tahap | Hasil yang perlu dibuktikan |
| --- | --- |
| **1. Uji integrasi Telegram** | Satu akun promosi menerima broadcast asli. Gambar, caption, identitas pengirim, dan atribusi forward diperiksa dengan kirim langsung serta jadwal sekali kirim di grup uji. Uji juga topik jika dibutuhkan. |
| **2. Buat dashboard multi-akun** | Dua akun terhubung dengan daftar grup terpisah. Uji pemilihan satu grup dan beberapa grup, serta grup yang masuk melalui dua tag agar hanya dikirimi sekali. |
| **3. Selesaikan jadwal dan riwayat** | Jadwal berjalan saat dashboard ditutup. Pembatalan per tujuan tercatat, termasuk kondisi salah satu pesan terlanjur dikirim. |
| **4. Uji kegagalan dan rilis terbatas** | Uji sesi yang dicabut, izin grup hilang, sumber diproteksi, satu tujuan gagal, konfirmasi ganda, dan restart saat status kirim belum pasti. Setelah lulus, gunakan beberapa grup LPM yang sudah dipilih. |

## 7. Tech Stack

| Lapisan | Pilihan | Alasan |
| --- | --- | --- |
| Dashboard dan backend | **Laravel + Blade** | Satu proyek untuk login, halaman pengelolaan, validasi, riwayat, dan integrasi worker. Blade cukup untuk formulir, daftar grup, dan preview versi awal. |
| Integrasi Telegram | **TDLib dengan antarmuka JSON**, dijalankan sebagai layanan internal | Menangani login, penyimpanan sesi, daftar chat, forward, jadwal, dan pembaruan status. Layanan mempertahankan satu klien aktif per akun yang terhubung. |
| Penyimpanan data aplikasi | **PostgreSQL** | Menyimpan konfigurasi, pengiriman, dan status per tujuan dengan transaksi serta batasan unik. |
| Pemrosesan latar belakang | **Laravel Queue dengan driver database** | Menangani permintaan ke Telegram dan sinkronisasi yang memerlukan pekerjaan latar belakang. Eksekusi jadwal kirim yang sudah diterima berjalan di server Telegram. |
| Deployment awal | **Docker Compose pada VPS** | Menjalankan web, worker, PostgreSQL, dan layanan TDLib dengan volume persisten. Dashboard diakses lewat HTTPS, sedangkan layanan Telegram dan database berada di jaringan internal. |

Konfirmasi kontrak dan versi TDLib melalui tahap uji integrasi lebih dulu, terutama pemetaan status pesan terjadwal, pembatalan, dan topik. Kunci versi dependensi setelah uji berhasil. [Panduan integrasi TDLib](https://core.telegram.org/tdlib/getting-started) · [Dokumentasi Laravel Queues](https://laravel.com/docs/13.x/queues).

## 8. Kesimpulan

Versi pertama memberi Rajahemat satu dashboard untuk memilih akun Telegram pribadi, mengambil foto dan caption dari broadcast toko, serta meneruskannya ke satu atau beberapa grup yang tersimpan untuk akun itu. Jadwal sekali kirim memanfaatkan antrean Telegram dan setiap tujuan memiliki hasil yang dapat diperiksa sendiri.

Prioritas pengembangan adalah membuktikan forward asli dan penjadwalan dengan satu akun serta dua grup uji. Setelah hasilnya sesuai dengan forward manual, perluas ke beberapa akun dengan daftar grup terpisah, pembatalan jadwal, dan riwayat pengiriman.
