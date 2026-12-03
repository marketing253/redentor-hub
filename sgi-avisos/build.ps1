# Gera o instalador do SGI Redentor (app + avisos) com o SgiAvisos.exe embutido.
# Usa o compilador C# que já vem no Windows (.NET Framework 4), sem instalar nada.
# Saída: sgi-avisos\dist\Instalar-SGI-Redentor-<versão>.exe (opcional: a forma normal
# de instalar é pelo navegador, com o manifesto do SGI e os avisos por push).
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$obj  = Join-Path $root 'obj'
$dist = Join-Path $root 'dist'
$csc  = "$env:WINDIR\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
$ico  = Join-Path $root 'sgi.ico'
New-Item -ItemType Directory -Force $obj, $dist | Out-Null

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
Get-Item $out | Select-Object FullName, Length
