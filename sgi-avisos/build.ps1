# Gera o instalador do SGI Redentor (app + avisos) com o SgiAvisos.exe embutido.
# Usa o compilador C# que já vem no Windows (.NET Framework 4), sem instalar nada.
# Saídas: sgi-avisos\dist\Instalar-SGI-Redentor-<versão>.exe e a cópia que o SGI
# oferece para baixar, apps\downloads\Instalar-SGI-Redentor.exe (essa vai no Git).
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$obj  = Join-Path $root 'obj'
$dist = Join-Path $root 'dist'
$web  = Join-Path (Split-Path $root) 'apps\downloads'
$csc  = "$env:WINDIR\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
$ico  = Join-Path $root 'sgi.ico'
New-Item -ItemType Directory -Force $obj, $dist, $web | Out-Null

$refs = '/r:System.Windows.Forms.dll', '/r:System.Drawing.dll', '/r:System.Security.dll', '/r:System.Web.Extensions.dll'
$app  = Join-Path $obj 'SgiAvisos.exe'
& $csc /nologo /target:winexe /optimize+ "/win32icon:$ico" "/out:$app" @refs (Join-Path $root 'SgiAvisos.cs')
if ($LASTEXITCODE) { throw "SgiAvisos.cs não compilou ($LASTEXITCODE)" }

$ver = if ((Get-Content (Join-Path $root 'SgiAvisos.cs') -Raw) -match 'Versao = "([^"]+)"') { $matches[1] } else { '0.0.0' }
$verSetup = if ((Get-Content (Join-Path $root 'Setup.cs') -Raw) -match 'AssemblyVersion\("(\d+\.\d+\.\d+)') { $matches[1] } else { '?' }
if ($ver -ne $verSetup) { throw "Versão diferente: SgiAvisos.cs $ver x Setup.cs $verSetup" }

$out = Join-Path $dist "Instalar-SGI-Redentor-$ver.exe"
& $csc /nologo /target:winexe /optimize+ "/win32icon:$ico" "/out:$out" /r:System.Windows.Forms.dll "/resource:$app,SgiAvisos.exe" "/resource:$ico,sgi.ico" (Join-Path $root 'Setup.cs')
if ($LASTEXITCODE) { throw "Setup.cs não compilou ($LASTEXITCODE)" }
Copy-Item $out (Join-Path $web 'Instalar-SGI-Redentor.exe') -Force
Get-Item $out, (Join-Path $web 'Instalar-SGI-Redentor.exe') | Select-Object FullName, Length
