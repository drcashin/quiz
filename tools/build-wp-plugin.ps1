# Builds the WordPress plugin zip (dist\dk-quiz.zip) from this folder.
# The plugin carries its own copy of the quiz pages; run this after changing any page, then upload the zip
# in WordPress (Plugins -> Add New -> Upload Plugin, and choose "Replace current with uploaded").
#
#   powershell -ExecutionPolicy Bypass -File tools\build-wp-plugin.ps1

$ErrorActionPreference = 'Stop'
$root   = Split-Path -Parent $PSScriptRoot
$plugin = Join-Path $root 'wordpress\dk-quiz'
$app    = Join-Path $plugin 'app'
$dist   = Join-Path $root 'dist'
$stage  = Join-Path $env:TEMP 'dk-quiz-build'

# 1. The quiz pages, as used by the stand-alone version
if (Test-Path $app) { Remove-Item $app -Recurse -Force }
New-Item -ItemType Directory -Force -Path (Join-Path $app 'quiz_files') | Out-Null
foreach ($f in 'start.html', 'quiz.html', 'quiz.ico') { Copy-Item (Join-Path $root $f) $app }
foreach ($f in 'scoreboard.html', 'leaderboard.html', 'cartwall.html', 'countdown30.wav', 'wallpaper.jpg', 'quiz.ico') {
  Copy-Item (Join-Path $root "quiz_files\$f") (Join-Path $app 'quiz_files')
}
# optional sounds, if they're there
foreach ($f in 'drumroll.wav', 'drumroll.mp3') {
  $src = Join-Path $root "quiz_files\$f"
  if (Test-Path $src) { Copy-Item $src (Join-Path $app 'quiz_files') }
}
# 2. The WordPress versions of library.js and config.js
Copy-Item (Join-Path $plugin 'app-overrides\quiz_files\*') (Join-Path $app 'quiz_files') -Force

# 3. Zip it as dk-quiz\..., without the overrides folder
if (Test-Path $stage) { Remove-Item $stage -Recurse -Force }
New-Item -ItemType Directory -Force -Path (Join-Path $stage 'dk-quiz') | Out-Null
Get-ChildItem $plugin | Where-Object { $_.Name -ne 'app-overrides' } | Copy-Item -Destination (Join-Path $stage 'dk-quiz') -Recurse
New-Item -ItemType Directory -Force -Path $dist | Out-Null
$zip = Join-Path $dist 'dk-quiz.zip'
if (Test-Path $zip) { Remove-Item $zip }
Compress-Archive -Path (Join-Path $stage 'dk-quiz') -DestinationPath $zip
Remove-Item $stage -Recurse -Force
Write-Host "Built $zip"
