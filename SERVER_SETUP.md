# Server Setup

> Catatan konfigurasi server untuk menjalankan repo ini di perangkat lain.
> Ganti nilai dalam kurung siku `[...]` sesuai environment masing-masing.

## Prasyarat

- PHP 8.1+ dengan PHP-FPM, PDO MySQL, `mbstring`, dan `ZipArchive` (contoh di bawah memakai PHP 8.4-FPM)
- MySQL 5.7+ atau MariaDB yang kompatibel
- nginx, Apache/LiteSpeed, atau web server kompatibel lainnya
- HTTPS untuk production, baik melalui TLS langsung maupun reverse proxy tepercaya

### PHP Runtime Security

PHP 8.1 adalah batas kompatibilitas aplikasi, bukan jaminan bahwa branch tersebut
masih menerima perbaikan keamanan upstream. Untuk production, gunakan branch PHP
yang masih didukung dan pasang security update dari vendor OS, hosting, atau
runtime secara rutin.

Site Health dan widget dashboard membandingkan versi PHP yang melayani permintaan web
dengan [rilis keamanan PHP 17 Desember 2026](https://www.php.net/ChangeLog-8.php#8.4.29):
`8.2.37`, `8.3.38`, `8.4.29`, `8.5.14`, atau `8.6.1` sesuai branch. Pemeriksaan ini
langsung tersedia tanpa pemindaian berkas. Perbarui PHP di server atau melalui
penyedia hosting. Branch yang telah melewati masa dukungan ditandai
unsupported. Pemeriksaan ini memakai `PHP_VERSION`, sehingga tidak dapat
mendeteksi security backport vendor yang mempertahankan nomor versi lama;
konfirmasikan package/build yang terpasang dengan vendor sebelum menyimpulkan
status patch.

Lolos dari patch floor hanya menilai advisory yang tercantum. Hasil itu bukan audit
keamanan host, tidak membuktikan runtime bebas dari kerentanan lain, dan tidak
membuktikan ada atau tidaknya kompromi.

## 1. Shared hosting dan grup tepercaya

Pondasi memilih `RUNTIME_PERMISSION_MODEL` saat instalasi dan menyimpannya di `cfg/.env`.
Gunakan satu model dan satu lokasi lock untuk PHP web, cron, dan CLI.

| Model | Direktori runtime | Lock | Kapan digunakan |
|---|---|---|---|
| `single` | `0700` | `0600` | Semua proses situs berjalan sebagai satu akun hosting terisolasi. Tidak perlu grup khusus atau sudo. |
| `group` | `02770` | `0660` | PHP dan proses deployment berbeda akun tetapi satu grup khusus situs yang tepercaya. |
| `auto` atau kosong | mengikuti direktori lock | mengikuti model | Untuk instalasi lama. Lock privat `0700` memilih `single`; instalasi grup tetap `group`. |

Pondasi memprioritaskan direktori grup setgid yang sudah disiapkan, lalu membandingkan pemilik direktori dengan proses PHP. Jika PHP dan cron berbeda akun, siapkan grup sebelum instalasi. Jangan berbagi grup penulis dengan pelanggan hosting lain. Mode `group` dapat menerima `0770` tanpa setgid hanya jika GID efektif sesuai dan berkas lock mempunyai grup yang benar. Jangan menggunakan `0777`.

Sebelum mengubah model pada situs yang sudah berjalan, hentikan sementara semua pekerja web dan cron. Cadangkan state privat, sesuaikan pemilik, grup serta mode direktori dan berkas lock yang sudah ada, lalu jalankan kembali semua pekerja dengan konfigurasi yang sama. Jangan hapus atau pindahkan lock aktif. `php tools/fix-permissions.php` memeriksa dan menyesuaikan direktori runtime lokal yang sudah ada; alat ini tidak memigrasikan kepemilikan atau isi direktori. Pastikan akses cron dengan akun cron sebenarnya.

**Settings → Site Health → Filesystem & Runtime Compatibility → Test storage** menguji tulis/baca, konflik lock dan penggantian file sementara dari PHP web. Status direktori hanya pemeriksaan awal. Jika `chmod` dibatasi, izin yang sudah benar tetap berfungsi. Operasi yang perlu mengganti mode (misalnya publikasi direktori tema dari staging privat), mempertahankan grup atau menjalankan skrip dapat memerlukan bantuan penyedia hosting. Gunakan instalasi manual bila perlu. Penyimpanan sesi, `flock` yang andal dan penggantian berkas pada filesystem yang sama tetap diperlukan. HTTP 503 saat bootstrap: periksa log PHP dengan penanda `[runtime-storage]`, model, pemilik dan akses direktori lock. Jangan menonaktifkan lock.

### Contoh server terkelola (`group`)

Gunakan satu trusted deployment group yang dipakai user CLI (`[user]`) dan PHP-FPM. Contoh berikut memakai grup `www-data`:

```bash
sudo usermod -aG www-data [user]
```

Verifikasi:
```bash
groups [user]     # harus ada www-data
```

## 2. Direktori & Permission

Jangan memberi group-write ke seluruh proyek tanpa kebutuhan. Beri PHP-FPM akses tulis ke runtime state, upload/private storage, dan target Core hanya bila dashboard-managed updates diaktifkan.

```bash
# Siapkan direktori baru. Sesuaikan grup dan SESSION_SAVE_PATH dengan deployment.
sudo install -d -o [user] -g www-data -m 2770 /path/to/project/cfg/var
sudo install -d -o [user] -g www-data -m 2770 /path/to/project/cfg/var/sessions
sudo install -d -o [user] -g www-data -m 2770 /path/to/project/cfg/var/theme-operation-locks

# Theme lifecycle locks (gunakan filesystem Linux native, bukan /mnt/c)
sudo install -d -o [user] -g www-data -m 2770 /var/lib/php/[project]-theme-locks

# Atomic plugin state (gunakan filesystem Linux native, bukan /mnt/c)
sudo install -d -o [user] -g www-data -m 2770 /var/lib/php/[project]-plugin-state

# Atomic update-status snapshots (gunakan filesystem Linux native, bukan /mnt/c)
sudo install -d -o [user] -g www-data -m 2770 /var/lib/php/[project]-update-state

# Private files (writeable by PHP-FPM)
sudo install -d -o [user] -g www-data -m 2770 /path/to/project/private_files
```

For production, configure a separate `SESSION_INTEGRITY_SECRET` in `.env` with at
least 32 random characters. This signs the native session bytes before PHP reads
them, so a modified session file is rejected before deserialization. Existing
unsigned sessions are intentionally invalidated when this is first enabled; users
must log in again. Keep the secret outside Git and rotate it only during a planned
session invalidation window.

## Outgoing Email

Core menyediakan Mail API dengan transport bawaan `native`. Transport ini menyerahkan pesan ke konfigurasi `mail()` milik PHP/hosting; Core tidak menjalankan mail server sendiri.

- Atur identitas pengirim dan transport melalui **Settings > Email**.
- Pastikan konfigurasi PHP-FPM, bukan hanya PHP CLI, memiliki transport email yang berfungsi.
- Gunakan tombol test email dan periksa SPF, DKIM, serta DMARC domain pengirim.
- Nilai `true` dari transport native hanya berarti pesan diterima oleh transport lokal, bukan dipastikan masuk inbox.
- SMTP atau provider API dapat disediakan plugin dengan mendaftarkan transport ke `jy_mail_register_transport()`; plugin fitur tetap memanggil `jy_mail_send()`.

Fallback environment tersedia di `cfg/.env` melalui `MAIL_TRANSPORT`, `MAIL_FALLBACK_TRANSPORT`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAIL_REPLY_TO`, dan `MAIL_LOG`. Pengaturan database dari dashboard memiliki prioritas.

## 3. nginx

Letakkan di `/etc/nginx/sites-enabled/[domain]`:

```nginx
server {
    listen 80;
    server_name [domain];
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    server_name [domain];
    root /path/to/project/public;
    index index.php index.html;
    server_tokens off;

    # Configure the certificate and baseline security headers here.
    # HSTS must be enabled only after every required hostname supports HTTPS.
    # To remove the Server header entirely, install nginx headers-more and use:
    # more_clear_headers Server;

    location @jyavani_404 {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /path/to/project/app/frontend_404.php;
        fastcgi_param SCRIPT_NAME /frontend_404.php;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location = /cfg { error_page 418 = @jyavani_404; return 418; }
    location ^~ /cfg/ { error_page 418 = @jyavani_404; return 418; }
    location = /dev_lock.php { error_page 418 = @jyavani_404; return 418; }
    location ~ (^|/)\.(?!well-known(?:/|$)) { error_page 418 = @jyavani_404; return 418; }
    location ~* \.(?:ini|env|log|sh|sql|bak|dist|ya?ml|md)(?:/|$) { error_page 418 = @jyavani_404; return 418; }
    location ~* ^/views/.*\.php(?:/|$) { error_page 418 = @jyavani_404; return 418; }

    # Existing public uploads stay on nginx's fast path. Missing files, including
    # assets moved into Core quarantine, use the themed CMS 404 instead of the
    # default nginx error page. Keep these ^~ blocks before regex locations.
    location ^~ /static/img/ {
        try_files $uri @jyavani_404;
        expires 7d;
        add_header Cache-Control "public, immutable";
    }
    location ^~ /static/files/ {
        try_files $uri @jyavani_404;
        expires 7d;
        add_header Cache-Control "public, immutable";
    }

    location ~* ^/views/.*\.(?:css|js|mjs|map|png|jpe?g|gif|ico|svg|webp|avif|woff2?|ttf|eot|otf)$ {
        try_files $uri =404;
        expires 7d;
        add_header Cache-Control "public, immutable";
    }
    location /views/ { error_page 418 = @jyavani_404; return 418; }

    location / {
        error_page 403 = @jyavani_404;
        try_files $uri $uri/ /router.php?$args;
    }

    location = /sw.js {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/router.php;
        fastcgi_param SCRIPT_NAME /router.php;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location = /manifest.webmanifest {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/router.php;
        fastcgi_param SCRIPT_NAME /router.php;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location ~ \.php$ {
        try_files $uri /router.php =404;
        include fastcgi.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_read_timeout 300s;
    }
}
```

The named `@jyavani_404` handler pins FastCGI to Core's 404 renderer. It keeps
physical directories, `/cfg/`, dotfiles, sensitive extensions, and PHP views
indistinguishable without deriving an executable script path from the request.
Keep every sensitive regex before the generic PHP and static-asset locations.
The `/static/img/` and `/static/files/` locations are also security boundaries:
real files are served directly, while missing or quarantined paths execute the
same themed 404 handler. Without these blocks, a broad static-extension location
can return nginx's built-in 404 before Core runs.

`server_tokens off` suppresses the nginx version but does not remove nginx's
built-in `Server` response header. Complete product masking requires the optional
headers-more module (`more_clear_headers Server;`) or equivalent header removal
at the reverse proxy. PHP cannot remove a header added later by nginx.

`location = /sw.js` must remain an exact root route and must execute `router.php`, even if a physical `public/sw.js` remains from an older plugin. Core supplies the install/activate lifecycle and appends active plugin contributions. When no plugin contributes code, Core still returns a lifecycle-only worker so browsers replace stale push handlers. `location = /manifest.webmanifest` must likewise execute `router.php` so an active plugin route can generate it and stale files cannot take precedence. Verify both endpoints with `curl -I`; responses must be `200`, use the expected JavaScript/manifest MIME, and must not be HTML.

The web manifest must be served as `application/manifest+json`. If the system-wide `/etc/nginx/mime.types` does not map `webmanifest`, add `application/manifest+json webmanifest;` to the `types` block. Keep the dedicated exact location in either case so a stale physical file cannot bypass Core routing.

## Apache / LiteSpeed

Core ships `public/.htaccess` for Apache-compatible deployments. Enable
`mod_rewrite` and `mod_headers`, allow the web root to use `FileInfo`, `Options`,
and `AuthConfig` overrides, and point the virtual-host document root to
`public/`. The rules route dotfiles, sensitive extensions, `dev_lock.php`, and
direct PHP view requests through Core's cosmetic 404 before physical-file or
per-directory authorization runs. They also apply the same browser security
headers to static responses that PHP emits for dynamic responses.

Shared Apache/LiteSpeed deployments use this same `public/.htaccess` flow.
Existing files under `/static/img/` and `/static/files/` are served directly;
missing or quarantined assets continue to `router.php` and Core's themed 404.
Keep `Options -MultiViews` enabled so content negotiation cannot intercept a
missing asset path. This behavior requires the domain document root to be the
CMS `public/` directory and the hosting layer to honor rewrite rules.

Do not replace the early sensitive-path rewrites with `[F]` or rely only on
`Require all denied`: those controls prevent execution but expose resource
existence with a server-generated 403. Keep the deny rules as defense in depth
after the rewrites. If a proxy or CDN serves static files without consulting
the origin `.htaccess`, configure the same six headers at that layer and verify
the final public response independently.

**Penting:** Baris `fastcgi_param HTTPS on;` hanya diperlukan jika reverse proxy
men-terminate HTTPS lalu mengirim HTTP ke origin. Jangan menambahkannya pada
virtual host HTTP biasa. Tanpa indikator HTTPS yang benar:
- `$_SERVER['HTTPS']` tidak terisi → cookie session tidak mendapat flag `Secure`
- PHP menghasilkan URL `http://...` bukan `https://...` → kena **mixed content block**

Jika server langsung punya SSL, `fastcgi.conf` meneruskan nilai `$https`; tidak
perlu memaksa `HTTPS on`.

## 4. Database

Gunakan Pondasi untuk instalasi baru. Jika deployment memerlukan import manual yang telah direview, import `schema/default.sql`, kemudian `schema/translations.sql`, dan pastikan ledger migrasi tetap konsisten. Konfigurasi koneksi berada di `cfg/.env` (copy dari `cfg/env-sample`).

### Timezone

Timezone situs disimpan sebagai setting IANA `site_timezone`, bukan di `.env` atau konfigurasi `date.timezone` PHP. Saat bootstrap, Core mengatur timezone PHP dan session MySQL utama. Tabel timezone MySQL disarankan agar nama zona dan perubahan DST dapat diterapkan langsung; jika tabel tersebut tidak tersedia, Core memakai offset numerik zona saat request dimulai.

Worker yang berjalan lama harus memperbarui timezone session database pada setiap siklus. Plugin yang membuat koneksi PDO sendiri harus memanggil `app_db_set_session_timezone()`. Setting `date_format` dan `time_format` hanya memengaruhi tampilan manusia, bukan nilai database, API, sitemap, archive route, atau permalink.

### Scheduled Publication

Jalankan worker Core setiap menit agar Article, Page, dan Theme Content berstatus **Scheduled** dipublikasikan saat instant UTC-nya jatuh tempo:

```cron
* * * * * cd /path/to/project && /usr/bin/php tools/publish-scheduled.php >> /var/log/[project]-scheduler.log 2>&1
```

Worker memproses maksimum 100 item per eksekusi secara default. Gunakan `--limit=500` bila diperlukan. Eksekusi bersamaan aman: perubahan status memakai kondisi due-time atomik sehingga satu item hanya berhasil dipublikasikan sekali. Pastikan user cron dapat membaca `cfg/.env`, terhubung ke database, dan menulis tujuan log. Pantau exit code dan log; tanpa worker aktif, item tetap aman sebagai draft terjadwal dan tidak tampil di frontend.

Setelah task server terverifikasi, aktifkan **Scheduled publishing** di bagian paling bawah **Site Settings → Timezone**. Setting ini sengaja nonaktif secara default dan hanya mengontrol ketersediaan status Scheduled di editor; worker tetap menyelesaikan item yang sudah terjadwal agar antrean lama tidak terjebak.

### Access Log Retention

Jika Access Log diaktifkan, jalankan worker berikut setiap hari agar backlog besar
tetap dipangkas sesuai retention yang dipilih Site Owner:

```cron
15 2 * * * cd /path/to/project && /usr/bin/php tools/prune-access-log.php >> /var/log/[project]-access-log.log 2>&1
```

Request dokumen juga menjalankan pruning opportunistic dalam batch kecil, termasuk
saat kedua recorder dinonaktifkan. Worker CLI tetap direkomendasikan agar cleanup
tidak bergantung pada traffic. Worker memproses maksimum 500.000 row per eksekusi;
jika backlog masih ada, checkpoint tetap due sehingga cron berikutnya melanjutkan.

## 5. Environment (.env)

```bash
cp cfg/env-sample cfg/.env
```

Isi minimal:
```env
DB_NAME=[db_name]
DB_HOST=localhost
DB_PORT=3306
DB_USER=[db_user]
DB_PASS=[db_pass]
DB_SESSION_WAIT_TIMEOUT=
APP_DEBUG=0
SESSION_DEBUG=0
PUBLIC_PATH=/absolute/path/to/project/public
APP_SITE_URL=https://example.com
SESSION_SAVE_PATH=/path/to/project/cfg/var/sessions
THEME_OPERATION_LOCK_DIR=/var/lib/php/[project]-theme-locks
PLUGIN_DISABLED_JSON=/var/lib/php/[project]-plugin-state/plugins-disabled.json
UPDATE_STATUS_FILE=/var/lib/php/[project]-update-state/update-status.json
PACKAGE_DOWNLOAD_TIMEOUT_SECONDS=240
PACKAGE_DOWNLOAD_ATTEMPTS=2
SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH=
SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY=
SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION=
DEV_LOCK_ENABLED=0
DEV_LOCK_PASSWORD_HASH=
SESSION_NAME=[session_name]
SESSION_LIFETIME=604800
SESSION_IDLE_TIMEOUT=0
SESSION_COOKIE_SAMESITE=Lax
SESSION_COOKIE_DOMAIN=
SESSION_COOKIE_PATH=/
SESSION_PHP_COOKIE_DISABLED=1
FORCE_HTTPS=1
SESSION_ALLOW_INSECURE_COOKIES=0
SESSION_SECRET=<random-64-char-hex>
PRIVATE_FILE_TOKEN_SECRET=<independent-random-secret>
MAIL_TRANSPORT=native
MAIL_FALLBACK_TRANSPORT=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME=[site_name]
MAIL_REPLY_TO=
MAIL_LOG=failures
RECAPTCHA_SITEKEY=
RECAPTCHA_SECRET=
PLUGIN_INSTALL_TIMEOUT_SECONDS=120
PLUGIN_INSTALL_OUTPUT_LIMIT=65536
```

`PUBLIC_PATH` boleh dikosongkan agar Core mendeteksi `public/`, `public_html/`, `www/`, atau `htdocs/`. Jika diisi, nilainya harus berupa direktori absolut yang sudah ada. Untuk split deployment, nilainya dapat menunjuk ke sibling web root seperti `/home/account/public_html`; logical release path tetap memakai `public/...`. Arahkan `root` nginx ke direktori yang sama. Jika installer publik tidak dapat menemukan `cfg/` secara relatif, expose `BACKEND_PATH=/absolute/path/to/project/cfg` ke PHP-FPM agar fresh-install bootstrap dapat menemukannya.

`APP_SITE_URL` adalah override origin kanonis khusus deployment. Gunakan URL HTTP/HTTPS lengkap dengan port opsional dan tanpa path, query, fragment, atau kredensial. Nilai ini mengalahkan **Settings > Site > Site URL**, sehingga database yang disalin antara production, staging, dan development tidak menghasilkan redirect atau tautan ke environment lain. Jika dikosongkan, Core memakai `site_url` dari database; setting legacy `site_host` hanya menjadi fallback untuk instalasi lama.

`DB_SESSION_WAIT_TIMEOUT` is optional. When set, it must be an integer from 1 to 31536000 and configures only the current MySQL session's idle timeout.

`DEV_LOCK_ENABLED=1` enables Core's pre-bootstrap gate for a staging or development environment. Set `DEV_LOCK_PASSWORD_HASH` to output generated offline with `php -r "echo password_hash('replace-me', PASSWORD_DEFAULT), PHP_EOL;"`; never store a plaintext gate password or commit the hash. The gate uses an isolated 12-hour host-only session and returns HTTP 503, `no-store`, and `noindex,nofollow,noarchive` until unlocked. Leave `DEV_LOCK_ENABLED=0` in production.

`THEME_OPERATION_LOCK_DIR` is optional on a native Linux project filesystem. It is required when the project is served from a mounted filesystem that cannot reliably preserve Unix owner/group/mode semantics, including WSL paths below `/mnt/c`. Use an absolute native Linux directory outside the public root, with the selected runtime model. Every web and CLI worker participating in theme/plugin operations must use the same directory.

`PLUGIN_DISABLED_JSON` is likewise optional on a native Linux project filesystem and required when the configured project filesystem cannot provide reliable `fsync`, atomic rename, and Unix modes. Point it to a file inside an absolute private native Linux directory. Core publishes the state file atomically with mode `0600` (single) or `0640` (group).

`UPDATE_STATUS_FILE` is optional on a native Linux project filesystem. Set it to an absolute file path on a native Linux filesystem when the project is served from WSL `/mnt` or another mount without reliable atomic rename and Unix mode behavior. Its parent directory must be writable by PHP-FPM; mode `02770` with the deployment user and PHP-FPM shared group is recommended.

`PACKAGE_DOWNLOAD_TIMEOUT_SECONDS` is the total package-transfer budget and defaults to 240 seconds; accepted values are 30–600. `PACKAGE_DOWNLOAD_ATTEMPTS` defaults to 2 and accepts 1–3. Retries occur only for transient transport and HTTP failures while time remains in the same total budget. Keep nginx `fastcgi_read_timeout` above the package budget so the initiating dashboard request can remain connected while the independently polled update operation completes.

`SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH`, `SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY`, and `SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION` are an optional all-or-none set for local extension integrity. The path must be an absolute private regular-file path, the key is strict base64 for a raw 32-byte Ed25519 public key, and the revision is the exact deployed 40-character lowercase hexadecimal source revision. Keep the signing private key off this server. Invalid or partial configuration, a payload/revision mismatch, and unavailable sodium support fail closed to unverified local extensions.

`PLUGIN_INSTALL_TIMEOUT_SECONDS` and `PLUGIN_INSTALL_OUTPUT_LIMIT` bound the fixed plugin `install.sh` runner. Defaults are 120 seconds and 65536 bytes; Core hard-caps them at 900 seconds and 1048576 bytes.

**Catatan per env:**
- `FORCE_HTTPS=1` + `SESSION_ALLOW_INSECURE_COOKIES=0` → cookie dengan flag Secure (wajib HTTPS)
- `FORCE_HTTPS=0` + `SESSION_ALLOW_INSECURE_COOKIES=1` → cookie HTTP untuk development lokal
- Request HTTPS selalu menghasilkan cookie `Secure`, walaupun flag development lama masih tersisa
- `SESSION_COOKIE_DOMAIN` — kosongkan untuk cookie host-only; ini juga paling aman untuk `.lan`, localhost, IP, dan alias lokal
- Pada WSL, Pondasi otomatis menempatkan session project `/mnt/<drive>/...` di direktori native Linux terisolasi di bawah temporary directory dan memverifikasi handler sebelum instalasi selesai. Untuk deployment jangka panjang, nilai itu boleh dipindahkan ke path native persisten di home Linux atau `/var/lib` dengan owner/group PHP-FPM yang benar

## 6. Private Media

Folder `private_files/` digunakan untuk menyimpan file yang tidak bisa diakses langsung via URL.

Struktur:
```
private_files/
  files/     ← file non-gambar (PDF, doc, dll)
  media/     ← gambar private, diorganisir per tahun/bulan
```

Controller: `app/controllers/PrivateMediaController.php`
Routing: `public/router.php` meneruskan `/private/media/...` ke controller tersebut.

## 7. Cloudflare Tunnel

```bash
cloudflared tunnel run [tunnel-name]
```

Config tunnel mengarah ke `http://localhost:80` (nginx port).

## Ringkasan Alur Request Private Image

```
Browser HTTPS
  → [reverse proxy / Cloudflare Tunnel]
    → nginx (HTTP, port 80)
      → try_files → fallback ke /router.php?$args
        → router.php parse path /private/media/view/?id=X
          → PrivateMediaController::view($pdo)
            → cek session (is_logged_in)
            → baca file dari private_files/media/.../
            → stream via PHP (fread)
```

## Cache halaman publik

Cache sisi server **nonaktif secara bawaan**. Cocok untuk satu host dengan penyimpanan lokal yang mendukung `flock` dan penggantian file atomik. PHP web dan CLI harus memakai direktori dan model runtime yang sama. Simpan `cfg/var/public-cache/` di luar web root. Jangan menyajikan file ini langsung lewat web server atau memulihkannya dari backup lama. Redis, plugin dan cron tidak diperlukan untuk pengisian saat halaman dikunjungi.

1. Pastikan URL situs dan skema HTTPS sesuai dengan yang diterima PHP. Buka **Settings → Server-side cache** dengan izin `core.settings.manage`. Matikan mode debug dan periksa pengaturan akses. Lakukan pengaktifan pertama saat tidak ada proses impor atau penulisan CLI.
2. Periksa tema aktif dan tema yang digunakan slot, router lokal, serta plugin. Hanya Site Owner yang dapat menyetujui komponen tanpa deklarasi kompatibilitas. Periksa kembali sesudah pembaruan versi atau perubahan kode lokal. Jangan menyetujui output yang berbeda antar pengunjung anonim pada URL sama. Lihat [kontrak ekstensi](cms.md#public-page-cache).
3. Pilih jenis halaman dan awalan path yang dikecualikan, misalnya `/account/` (satu per baris). Untuk satu konten, gunakan **Exclude this content from the public cache** di editor ketika cache aktif. Hanya path `/` atau segmen huruf ASCII, angka, `_` dan `-` dengan garis miring penutup yang memenuhi syarat. URL berparameter dan permintaan dengan cookie dilewati.
4. Masa segar bawaan 24 jam; bulan dihitung 30 hari dan tahun 365 hari. Masa tenggang setelah kedaluwarsa 7 hari, isi `0` untuk mematikannya. Batas awal 1.024 MB dan 10.000 entri; satu HTML maksimal 4 MiB. Jika batas tercapai halaman baru tetap dirender secara dinamis. Menyimpan konfigurasi mencabut generasi sebelumnya dan menghentikan antrean. File lama masih dihitung sampai dibersihkan.

CDN tetap dapat menyimpan aset statis sesuai header masing-masing. Untuk HTML, pertahankan `Cache-Control: private, no-store` dan jangan paksa penyimpanan di proxy atau CDN. Pencabutan di server tidak dapat menghapus salinan yang telanjur disimpan di luar server. Pengaturan cache ini tidak membutuhkan URL berakhiran `.html`.

### Pemeriksaan dan perawatan

Periksa header `X-Jyavani-Cache` menggunakan dua **GET** tanpa cookie ke URL publik yang sama. `MISS` berarti hasil baru tersimpan, `HIT` berarti salinan segar dibaca sebelum koneksi database. `BYPASS` atau header yang tidak ada berarti permintaan dilewati. `HEAD` dapat membaca tetapi tidak mengisi cache. Rasio hit di dashboard menghitung `HIT` dan `STALE` dari total `HIT`, `STALE`, dan `MISS`; statistik bersifat perkiraan.

```sh
curl -sS -D - -o /dev/null https://your-site.example/
php tools/public-cache.php status
```

Saat koneksi PDO awal gagal atau penyegaran sedang dikerjakan permintaan lain, salinan kedaluwarsa yang masih sah dalam masa tenggang dapat dikirim sebagai `STALE`. Tanpa salinan sah, permintaan yang memenuhi syarat saat koneksi gagal menerima `503` dan `Retry-After: 60`. Ini tidak menangani kegagalan kueri setelah koneksi berhasil. Formulir dan layanan langsung tetap membutuhkan backend. Uji gangguan hanya pada instalasi terisolasi. Uji regresi: `php tests/public_cache_contract.php` dan `php tests/public_cache_http_contract.php` (CLI, cURL, SQLite, PDO MySQL, dan server PHP lokal).

Tombol **Warm cache** dan **Refresh expired** hanya membuat antrean. Pengisian awal mencakup halaman utama, indeks, konten terbit, kategori, rute kanonis dan path tambahan dari ekstensi. Alias gambar, arsip, halaman penulis atau paginasi yang tidak ditemukan tetap diisi saat dikunjungi. Gunakan PHP CLI dengan cURL dari direktori situs:

| Perintah | Fungsi |
|---|---|
| `php tools/public-cache.php warm` | Mulai antrean pengisian baru. |
| `php tools/public-cache.php expired` | Mulai antrean penyegaran entri kedaluwarsa. |
| `php tools/public-cache.php run https://your-site.example` | Jalankan satu batch dan bersihkan satu dari 256 bagian penyimpanan. Origin harus tepat, tanpa path atau garis miring penutup. |
| `php tools/public-cache.php stop` | Batalkan antrean. Permintaan yang sudah berjalan bisa selesai. |
| `php tools/public-cache.php gc` | Pindai seluruh penyimpanan, buang entri tidak sah atau lewat masa tenggang dan hitung ulang penggunaan. |
| `php tools/public-cache.php purge` | Cabut semua entri dan batalkan antrean. Dapat dijalankan tanpa database. |

Contoh cron opsional setiap menit, sesuaikan lokasi dan origin. Bawaan 10 permintaan per batch (1–100), jeda 100 ms, anggaran mulai permintaan 40 detik. Periksa `status` sampai `stage` bernilai `done` dan `pending` nol. `gc` dan `purge` melakukan pemindaian penuh dengan penguncian; jadwalkan saat sepi untuk situs besar.

```cron
* * * * * /usr/bin/php /path/to/site/tools/public-cache.php run https://your-site.example
```

Untuk rollback atau perubahan langsung melalui SQL, berkas tema, plugin atau router: hentikan worker, nonaktifkan cache di Settings, jalankan `purge`, lalu periksa `status` dan akses anonim. Selesaikan perubahan dan tinjau kompatibilitas sebelum mengaktifkannya kembali. Jika path autentikasi atau origin berubah, simpan ulang Settings agar pengecualian diperbarui. Jangan menjalankan beberapa host dengan penyimpanan terpisah karena pencabutan tidak direplikasi.

## Archive Mode

Use this mode for retired installations. It is disabled by default. Back up the
site, keep a shell available for rollback and verify your Site Owner login first.
The existing development gate runs first. Leave it disabled for an archive.
Use HTTPS and remove the installer. Configure the following in the private
environment file. Keep the two JSON values on single lines.

```dotenv
ARCHIVE_MODE_ENABLED=1
ARCHIVE_BEHAVIOR=hard
ARCHIVE_PUBLIC_REDIRECT=https://example.org/
ARCHIVE_REDIRECTS={"/old-page/":"https://example.org/new-page/","/retired/":410}
ARCHIVE_PUBLIC_FILES=["/static/files/2026/01/report.pdf"]
```

The configured login path remains available. Only an authenticated, active
Site Owner can browse the original application, including the dashboard.
The archive is private, not read-only. A non-owner can still authenticate but
cannot browse the archive. Guests get 404 for unmatched URLs including
sitemaps, and robots.txt disallows crawling. Responses use noindex and
private no-store headers. These controls cannot erase existing third-party copies.

Choose Hard Archive (default for existing installations) for an empty 404.
Set ARCHIVE_BEHAVIOR=soft or select Soft Archive under Site Settings → Access
to render the active header, main.404 and footer for guest GET requests.
The normal theme slot assignment supports a Theme post override. Review all
visible menus, notices, templates, widgets and plugin output before enabling it.
The theme logo and favicon under /static/img/ are public in Soft Archive.
Allow additional uploads explicitly in Public files. The sidebar is suppressed.
Redirects and 410 rules take precedence in both modes.

Guest GET/HEAD requests use exact, case-sensitive paths, including trailing
slashes. The query is ignored and never forwarded. A numeric 410 retires a URL.
Only absolute HTTPS destinations are accepted. Leave the root destination empty
to hide the homepage. Use {} and [] for empty maps and lists. Invalid settings
return 503. Test permanent redirects on a temporary origin before deployment.
Set ARCHIVE_MODE_ENABLED=0 to restore normal application routing.

### Required upload protection for nginx

PHP cannot intercept files served directly. Before enabling archive mode replace
both existing /static/img/ and /static/files/ locations with the following
locations in the TLS server. Use the PHP socket for your deployment. This
requires ngx_http_auth_request_module. Do not expose an alternate alias,
storage origin, installer or executable upload handler.

```nginx
location = /_archive_check {
    internal;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/router.php;
    fastcgi_param JY_ARCHIVE_ASSET_CHECK 1;
    fastcgi_pass_request_body off;
    fastcgi_param CONTENT_LENGTH "";
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
location ^~ /static/img/ {
    auth_request /_archive_check;
    add_header Cache-Control "private, no-store" always;
    add_header X-Robots-Tag "noindex, noarchive" always;
    try_files $uri =404;
}
location ^~ /static/files/ {
    auth_request /_archive_check;
    add_header Cache-Control "private, no-store" always;
    add_header X-Robots-Tag "noindex, noarchive" always;
    try_files $uri =404;
}
```

Check
that fastcgi_params passes the original REQUEST_URI, cookies and user agent.
Repeat any server-level security headers in locations with add_header if
your nginx version does not inherit them. Validate with nginx -t and reload.
Remove the archive locations on rollback to restore normal static caching.
On Apache or a CDN, block direct access to uploads at the server or edge
before enabling this feature. The stock .htaccess does not protect static files.
Theme assets, custom public paths and external storage require separate review.
Purge old CDN and service-worker caches. Verify a guest cannot retrieve a
private upload, an allowed document returns 200, and an owner can view both.

### Dashboard access modes

Under Settings → Site Settings → Access, the Site Owner with settings management permission can use
one of Public (Normal), Dev Lock or Archived. Conflicting environment flags return HTTP 503 until corrected.
An enabled environment flag takes priority and makes the dashboard controls
read-only. With both environment flags absent or off, dashboard changes take
effect on the next request without editing the environment file. No restart
is needed. Set up the nginx upload locations above for both modes.

Archive redirects take one source path and one HTTPS destination or numeric
410 per line. The root destination has its own field. Public upload exceptions
use one exact path per line. Switch directly between modes and save. Archive rules are retained while inactive.
Dev Lock requires a separate 12–72 byte password. Only its hash is stored.
Unlock at the homepage, then log in as usual. Changing the password revokes
the previous unlock. Disabling Dev Lock clears its hash.

The private backend var directory must be writable by PHP and shared by all
application instances. Protect and back up var/site-access.json separately.
For emergency recovery restrict incoming traffic first, then move the private
file to a secure backup outside the web root. With no environment override,
a missing file restores public access. Restore the file to undo recovery.
