# Reverse Proxy + SSL (Certbot) di VPS

Aplikasi berjalan di container (port **8080**, sudah di-bind ke `127.0.0.1`
saja — tidak terbuka ke publik). Nginx host di VPS bertindak sebagai reverse
proxy: menerima trafik 80/443 dari publik, meneruskan ke `127.0.0.1:8080`,
dan Certbot menyediakan sertifikat SSL.

```
Browser ──https──▶ nginx host (80/443 + SSL) ──http──▶ 127.0.0.1:8080 ──▶ container app
```

## 0. Prasyarat (sudah dibereskan di kode)

- `bootstrap/app.php` → `$middleware->trustProxies(at: '*')` — Laravel
  mempercayai `X-Forwarded-Proto/For` dari nginx host sehingga semua link &
  redirect memakai `https` (tanpa ini: form POST di-redirect 301 → 419 CSRF).
- `docker-compose.yml` → port dibind `127.0.0.1:8080:8080` (reverse proxy
  saja yang bisa menjangkau app).
- `.env`: `APP_URL=https://<domain>` (sudah), `SESSION_SECURE_COOKIE=true`,
  `APP_ENV=production`.

> Perubahan di atas butuh **image baru** (kode berubah): di VPS
> `git pull && docker compose up -d --build app`.

## 1. Buat site nginx host (HTTP dulu — biar Certbot yang menambah SSL)

```bash
sudo nano /etc/nginx/sites-available/supervisi
```

Isi:

```nginx
server {
    listen 80;
    server_name supervisi.rendratriana.my.id;

    # Untuk challenge ACME saat Certbot (jangan dihapus)
    location /.well-known/acme-challenge/ {
        root /var/www/certbot;
    }

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_http_version 1.1;
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
    }
}
```

Aktifkan & muat ulang:

```bash
sudo ln -s /etc/nginx/sites-available/supervisi /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

## 2. Pasang & jalankan Certbot

```bash
sudo apt update && sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d supervisi.rendratriana.my.id
```

Certbot otomatis: menambah blok `listen 443 ssl`, mengisi
`ssl_certificate`, dan menambahkan redirect HTTP→HTTPS. Renovasi otomatis
lewat systemd timer (`sudo systemctl list-timers | grep certbot`).

Uji renovasi (opsional, kering):
```bash
sudo certbot renew --dry-run
```

## 3. Verifikasi

```bash
curl -s https://supervisi.rendratriana.my.id/up        # → {"status":"ok"}
curl -sI https://supervisi.rendratriana.my.id/login    # 200
# pastikan redirect http → https:
curl -sI http://supervisi.rendratriana.my.id/ | head -1
# pastikan port 8080 tidak terbuka dari luar:
curl -s -m 3 http://43.157.225.199:8080/up && echo "MASIH TERBUKA!" || echo "8080 tertutup ✓"
```

Login di browser (session HTTPS), coba simpan data — harusnya tidak ada 419.

## 4. Firewall (ufw)

```bash
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw allow OpenSSH
sudo ufw enable
# (8080 sudah hanya di loopback — tidak perlu dibuka)
```

## 5. Kalau nginx host sudah ada konfigurasi lain

- Jangan menimpa file site lain; tambah site baru seperti di atas.
- `server_name` harus mengarah ke IP VPS (DNS A record
  `supervisi.rendratriana.my.id → 43.157.225.199`).
- Kalau ada reverse proxy lain (Cloudflare, NPM), cukup mode "DNS Only"
  (tidak proxy) agar Certbot bisa validasi; atau pakai `--nginx` tetap jalan
  bila proxy menembus 80 ke VPS.

## Pemecahan masalah

| Gejala | Penyebab | Solusi |
|--------|----------|--------|
| 419 / redirect balik ke `http://` | header proxy tidak dipercaya | cek `trustProxies` di `bootstrap/app.php` + header `X-Forwarded-Proto` ada |
| `502 Bad Gateway` | container app tidak jalan / port salah | `docker compose ps`, `docker compose logs app` |
| Sertifikat gagal (challenge 404) | `.well-known` tidak tersedia / DNS belum mengarah | cek DNS, pastikan blok `.well-known` di site 80 |
| Login tidak tersimpan | `SESSION_SECURE_COOKIE` + akses via `http` | pastikan akses via `https://` saja |
