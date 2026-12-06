# ════════════════════════════════════════════════════════════════════
#  CBT ONLINE — One-Shot Deploy (local → live)
#
#  Alur: git add/commit lokal → push ke remote → (opsional) git pull
#        via SSH di live + clear OPcache.
#
#  Pakai:
#     .\deploy.ps1 "fix: nama perubahan"     # commit pesan + deploy
#     .\deploy.ps1                            # pesan otomatis (tanggal)
#     .\deploy.ps1 -SkipPull                   # hanya commit+push
#
#  SYARAT (sekali jalan, lihat komentar di bagian KONFIGURASI):
#     - Repo GitHub privat + remote git di server live sudah di-setup
#       (langkah reset git live sudah dilakukan sekali).
#     - SSH laptop → cPanel aktif (shell access + public key di cPanel
#       → Security → SSH Keys) untuk auto-pull.
# ════════════════════════════════════════════════════════════════════
param(
    [string]$Message = "",
    [switch]$SkipPull
)

$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

# ── KONFIGURASI (edit sekali, sesuaikan dengan server-mu) ─────────
$LiveSsh  = ''              # contoh: '[REDACTED]'
$LiveDir  = 'public_html/cbt'      # relatif dari home user cPanel
$Remote   = 'origin'               # nama remote git lokal
$CurlOpcache = 'https://cbt.veyraccreative.site/clear-opcache.php'
# ────────────────────────────────────────────────────────────────────

Write-Host "`n══ CBT DEPLOY $(Get-Date -f 'yyyy-MM-dd HH:mm') ══" -ForegroundColor Cyan

# 1 ── Commit lokal
git add -A
if ($LASTEXITCODE -ne 0) { Write-Error "git add gagal"; exit 1 }
git diff --cached --quiet
if ($LASTEXITCODE -eq 0) {
    Write-Host "[1/3] Tidak ada perubahan untuk di-commit." -ForegroundColor DarkGray
} else {
    if ([string]::IsNullOrWhiteSpace($Message)) { $Message = "deploy: $(Get-Date -f 'yyyy-MM-dd HH:mm')" }
    git commit -m $Message | Out-Null
    Write-Host "[1/3] Committed: $Message" -ForegroundColor Green
}

# 2 ── Push
$branch = (git rev-parse --abbrev-ref HEAD).Trim()
git push $Remote $branch
if ($LASTEXITCODE -ne 0) {
    Write-Error "Push gagal. Cek remote '$Remote' sudah ada? (git remote -v)"
    exit 1
}
Write-Host "[2/3] Push ke $Remote/$branch OK." -ForegroundColor Green

# 3 ── Pull di live (via SSH)
if ($SkipPull) {
    Write-Host "[3/3] SkipPull — jalankan sendiri di terminal cPanel: cbt-deploy" -ForegroundColor Yellow
    exit 0
}
if ([string]::IsNullOrWhiteSpace($LiveSsh)) {
    Write-Host "[3/3] \$LiveSsh di script ini belum diisi." -ForegroundColor Yellow
    Write-Host "      Isi dengan 'USERNAME@HOST' (contoh: u77oazzk@HOSTKAMU.com) lalu jalankan ulang." -ForegroundColor Yellow
    Write-Host "      Atau jalankan manual di Terminal cPanel:  cbt-deploy" -ForegroundColor Yellow
    exit 0
}

$sshCmd = "cd ~/$LiveDir && git pull --ff-only && curl -s '$CurlOpcache' > /dev/null && echo LIVE-OK"
Write-Host "[3/3] Pull di live via SSH ..." -ForegroundColor Cyan
$out = & ssh -o BatchMode=yes -o ConnectTimeout=15 $LiveSsh $sshCmd 2>&1
if ($out -match 'LIVE-OK' -and $LASTEXITCODE -eq 0) {
    Write-Host "[3/3] LIVE-OK — sudah online. Buka https://cbt.veyraccreative.site (Ctrl+F5)" -ForegroundColor Green
} else {
    Write-Host "[3/3] GAGAL di sisi live. Output SSH:" -ForegroundColor Red
    $out | Write-Host
    Write-Host "  Cek: shell access cPanel? public key laptop sudah di cPanel → SSH Keys?" -ForegroundColor Yellow
    exit 1
}
