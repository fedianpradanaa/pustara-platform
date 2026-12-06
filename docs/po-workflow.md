# Panduan Alur PO dan Mapping Buku

Panduan internal untuk memahami asal PO, nomor PO, approval, mapping buku, pelaporan supplier, dan perilaku edit di aplikasi.

## Ringkasan sumber PO

Dalam kode aplikasi saat ini, ada dua jalur yang membuat data header PO:

| Sumber | Nomor PO | Tanggal PO | Detail dan mapping awal |
| --- | --- | --- | --- |
| Upload file PO pembelian klien | Diisi dari file klien; tidak dibuat ulang oleh sistem | Diisi dari file | Membuat `tpo_header` dan `tpo_detail`. Mapping buku belum dibuat sampai approval admin. |
| Mapping Buku ke Client | Admin mengisi nomor baru atau menggunakan nomor otomatis `MAP-<UUID>` | Tanggal saat mapping dibuat, zona waktu Jakarta | Membuat `tpo_header`, `tpo_detail`, dan `tmapping_book` dalam satu proses. |

### Upload PO pembelian klien

File Excel pada worksheet `DATA` dibaca dengan susunan berikut:

- `B1`: client ID
- `B2`: nomor PO klien
- `B3`: tanggal PO
- `B4`: persentase supplier
- Baris 8 dan seterusnya: book ID di kolom A dan kuantitas di kolom B

PO baru dari jalur ini dibuat sebagai tipe pembelian, berstatus `1`, dan belum memiliki baris `tmapping_book`. Mapping dibuat kemudian saat PO disetujui admin.

Upload ulang untuk PO yang masih berstatus `1` **mengganti daftar detail PO** berdasarkan isi file yang diunggah; ini bukan penambahan baris secara otomatis. Karena itu unggah file yang berisi daftar lengkap terbaru, bukan hanya judul tambahan.

Catatan teknis: pencarian PO yang sudah ada dan penghapusan detail pada alur upload saat ini menggunakan nomor PO tanpa membatasi client ID dan tanggal. Hindari memakai nomor yang sama untuk PO berbeda sampai pencocokan tersebut diperketat.

Upload ulang ditolak bila nomor sudah digunakan oleh client atau tanggal berbeda, atau bila PO memiliki revisi yang menunggu approval.

Implementasi upload dan approval: [UploadPurchaseOrderController.php — uploadExcel](../app/Http/Controllers/Core/Transactions/UploadPurchaseOrderController.php#L580) dan [update](../app/Http/Controllers/Core/Transactions/UploadPurchaseOrderController.php#L497).

### Mapping Buku ke Client

Admin memilih client, nomor baru (atau otomatis), tipe dan jumlah masing-masing buku. Satu PO dapat berisi buku hibah dan penjualan; satu judul hanya boleh muncul sekali dalam PO. Buku hibah memiliki harga nol; buku penjualan menggunakan harga jual dan satu persentase supplier yang berlaku bagi seluruh penjualan dalam PO. Mapping langsung tercatat, tetapi laporan supplier **belum** dibuat.

Untuk memakai nomor yang sudah ada, pilih PO pada **Edit PO yang sudah dimapping** dalam form Mapping Buku, atau klik **Edit PO** di Data PO. Tambahkan buku pada daftar yang sudah muncul lalu simpan. Jangan membuat mapping baru dengan nomor yang sama. Contoh: 3 buku hibah pada `MAP-001`, kemudian tambah 2 buku penjualan melalui PO tersebut; setelah approval jumlahnya menjadi 5 buku dengan nomor `MAP-001`.

Implementasi: [BookMappingController.php](../app/Http/Controllers/Core/Transactions/BookMappingController.php#L207).

## Data yang mewakili PO

- `tpo_header`: identitas PO, client, nomor, tanggal, tipe, persentase supplier, dan status proses.
- `tpo_detail`: daftar buku, kuantitas, harga, dan tipe per buku. Data lama dengan tipe kosong mengikuti tipe header.
- `tmapping_book`: buku dan jumlah copy yang dimiliki client melalui PO.
- `tpo_paid_off`: baris per supplier untuk laporan PO dan pencatatan pembayaran.
- `tpo_revision`: usulan lengkap revisi penjualan yang menunggu approval; mapping dan detail aktif tetap dipertahankan sampai disetujui.
- `tpo_number_lock`: koordinasi pembuatan nomor antara mapping dan upload Excel.

Jalankan `php artisan migrate` pada database deployment sebelum memakai fitur, termasuk migrasi `2026_12_05_000001_add_mixed_po_revisions.php`. Rollback migrasi ditolak bila sudah ada revisi atau tipe per buku yang tersimpan, untuk mencegah hilangnya informasi transaksi; pemulihan memerlukan rencana migrasi data terlebih dahulu.

Ada dua waktu mapping dibuat:

1. Pada upload PO pembelian, admin membuat mapping ketika menyetujui PO.
2. Pada Mapping Buku ke Client, detail PO dan mapping dibuat bersamaan.

Lihat [PurchaseOrderWorkflow.php — mapBooks](../app/Services/PurchaseOrderWorkflow.php#L9) dan [sendToSuppliers](../app/Services/PurchaseOrderWorkflow.php#L31) untuk proses membuat mapping dan baris supplier.

## Approval dan status

| Status | Arti operasional | Dampak |
| --- | --- | --- |
| `0` | Menunggu langkah approval distributor/admin pada PO yang memakai tahap tersebut | Belum tersedia untuk edit melalui Mapping Buku. |
| `1` | PO masih pada tahap internal/open atau revisi penjualan menunggu approval | Admin dapat menyetujui client. Excel tidak dapat mengganti PO yang memiliki revisi menunggu approval. |
| `2` | Approval internal selesai dan PO menunggu dikirim ke supplier | Mapping sudah tersedia. Tombol **Approve Supplier** atau **Kirim Hibah** melakukan pengiriman. |
| `3` | PO sudah dikirim dan tampil di laporan supplier | Edit menarik laporan; perubahan penjualan memerlukan approval ulang, perubahan hibah saja kembali ke `2`. |
| `4` | Pembayaran supplier tercatat | Ini terutama status pada baris `tpo_paid_off`; bukan selalu perubahan `tpo_header.status`. PO tidak dapat diedit bila catatan pembayaran ada. |
| `5` | PO pembelian ditarik | Alur tarik hanya tersedia untuk PO pembelian berstatus `2`. Bukan status yang dapat diedit lewat Mapping Buku. |

Alur status dari endpoint approval:

```text
PO Excel baru: status 1 ── admin approve client ──> status 2
PO yang menunggu distributor: status 0 ── distributor approve ──> status 1
status 0/1 ── admin approve ──> status 2 + mapping dibuat
status 2 ── Approve Supplier / Kirim Hibah ──> status 3 + laporan supplier dibuat
status 2/3 ── revisi penjualan ──> status 1 ── approve client ──> status 2
status 3 ── unggah bukti pembayaran ──> status pembayaran supplier 4
status 2 (pembelian) ── tarik ──> status 5
```

Jalur hibah berhenti di status `2` setelah dibuat atau disetujui. Admin harus menekan **Kirim Hibah** untuk membuat laporan supplier; hibah tidak memerlukan pelunasan.

Supplier melihat PO setelah `sendToSuppliers` membuat baris `tpo_paid_off`. Laporan supplier membaca PO berstatus header `3` atau `4` dan mencocokkannya dengan data supplier/pembayaran. Dalam PO campuran, supplier yang hanya memiliki buku hibah tidak memerlukan pelunasan; supplier yang memiliki buku penjualan dapat dilunasi, berdasarkan nilai penjualannya.

## Perilaku Edit PO

Edit tersedia dari tombol **Edit PO** pada Data PO dan membuka PO yang sama di menu Mapping Buku.

1. Hanya PO berstatus header `2` atau `3` yang sudah mempunyai mapping dapat dimuat untuk diedit.
2. PO berstatus `0` atau `1` tidak diedit melalui Mapping Buku. Tahap approval internal tetap berjalan melalui alur semula.
3. Nomor PO, tanggal, dan client tetap sama. Buku yang tetap berupa penjualan mempertahankan harga PO; buku yang baru menjadi penjualan menggunakan harga katalog saat revisi disimpan. Buku hibah bernilai nol.
4. Penambahan, penghapusan, perubahan jumlah atau tipe buku penjualan, maupun perubahan persentase supplier, memerlukan approval ulang. Usulan disimpan pada status `1`; detail dan mapping lama tetap aktif, sehingga buku baru belum bisa diakses client. Admin dapat memeriksa usulan melalui **Detail**, lalu memilih **Approve Client**. Setelah disetujui, detail dan mapping diperbarui bersama dan PO menjadi status `2`.
5. Jika perubahan hanya mengenai buku hibah, detail dan mapping langsung diperbarui dan PO menjadi status `2`.
6. Jika ada status pembayaran atau gambar pembayaran supplier, edit ditolak. Jika belum ada, laporan supplier lama ditarik saat perubahan disimpan. Setelah revisi selesai, kirim PO kembali agar supplier melihat versi terbaru.
7. Tidak ada PO baru yang dibuat saat edit. PO yang sudah lunas atau ditarik tidak bisa diedit melalui fitur ini. PO yang menunggu approval revisi tidak dapat diedit lagi sampai approval selesai.

Implementasi: [showOrder dan updateOrder](../app/Http/Controllers/Core/Transactions/BookMappingController.php#L54), tombol edit di [UploadPO.vue](../resources/js/home/components/UploadPO.vue#L213), dan tes alur di [BookUploadCompatibilityTest.php](../tests/Feature/BookUploadCompatibilityTest.php#L415).

## Checklist operasional

- Untuk PO sekolah, nomor dapat diambil dari file PO atau diisi saat membuat mapping; nomor otomatis berformat `MAP-<UUID>`.
- Sebelum approval internal selesai, gunakan alur approval dan upload PO yang sesuai; jangan membuat mapping PO kedua untuk menggantikan PO yang sama.
- Bila file Excel diunggah ulang pada status `1`, masukkan seluruh daftar buku PO terbaru.
- Bila PO sudah berstatus `2` atau `3`, gunakan **Edit PO** agar detail PO dan mapping tidak berbeda.
- Jika PO sudah pernah tampil di supplier lalu diedit, ingat untuk mengirimkannya kembali setelah perubahan disimpan dan approval yang diperlukan selesai.
- Jangan mengedit PO yang sudah memiliki pembayaran supplier; sistem memang menolak perubahan tersebut.
