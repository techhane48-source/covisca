# ============================================================
# covisca.com — 23eb01a PRE_LAUNCH yayına alma (tek seferlik)
# KULLANIM: $env:COVISCA_SSH="u123456789@ssh.hostinger.com" sonra bu betiği koş.
# Gerçek tahsilat KAPALI kalır (PAYMENT_MOCK_ENABLED=0; iyzico anahtarları girilmez).
# ============================================================
$ErrorActionPreference = "Stop"
$ssh = $env:COVISCA_SSH
if (!$ssh) { Write-Error "COVISCA_SSH ayarlanmadı. hPanel → Gelişmiş → SSH erişimi → ana bilgisayar + kullanıcı."; exit 1 }
$sshKey = "$env:USERPROFILE\.ssh\opencode_ed25519"
$repo = "C:\Users\berke\OneDrive\Belgeler\Varsayılan Proje\melontik-klon"

# 1) Uzakta mevcut durumun YEDEĞİ (mevcut site silinmez)
ssh -i $sshKey $ssh "mkdir -p ~/backups && if [ -d ~/htdocs ]; then tar -czf ~/backups/htdocs-pre-covisca-$(date +%s).tar.gz -C ~ htdocs 2>/dev/null || true; fi && echo YEDEK-OK"

# 2) Kodu ayrı dizine yükle (canlıya dokunmadan)
scp -i $sshKey -r "$repo\server\php" "${ssh}:~/covisca-staging-app/"
ssh -i $sshKey $ssh "cp ~/covisca-staging-app/php/.env.example ~/covisca-staging-app/.env 2>/dev/null || true; mkdir -p ~/covisca-staging-app/php/data ~/covisca-staging-app/php/data/backups ~/covisca-staging-app/php/data/audit; chmod 700 ~/covisca-staging-app/php/data; echo YUKLEME-OK"

# 3) Sunucuda doğrulama + ilk kurulum (parola TTY'den gizli girilir)
ssh -t -i $sshKey $ssh "cd ~/covisca-staging-app/php && php -v && (php -m | grep -E 'pdo_sqlite|sqlite3|openssl|mbstring|curl' || echo 'EKLENTI EKSIK') && php admin.php create <KURUCU-MAIL> '<Ad Soyad>' super_admin && php backup.php 14 && echo KURULUM-OK"

# 4) hPanel (ELLE, 3 dakika):
#    a) Domain → Alt dizine yönlendir: covisca.com → ~/covisca-staging-app/php/public
#    b) SSL: Force HTTPS açık
#    c) .env değerleri: SMTP_PASSWORD (Hostinger mail), PAYMENT_PROVIDER=mock, PAYMENT_MOCK_ENABLED=0
#    d) Cron: HOSTINGER_DEPLOYMENT.md §5

# 5) Bu betik bittikten sonra dışarıdan smoke: /healthz /fiyat /hukuki/privacy /iletisim → 200; kayıt akışı testi
