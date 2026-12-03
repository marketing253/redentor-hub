# Gera dist\Instalar-SGI-Avisos-<versão>.exe com o SgiAvisos.exe embutido.
# Usa o compilador C# que já vem no Windows (.NET Framework 4), sem instalar nada.
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$obj  = Join-Path $root 'obj'
$dist = Join-Path $root 'dist'
$csc  = "$env:WINDIR\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
New-Item -ItemType Directory -Force $obj, $dist | Out-Null

$refs = '/r:System.Windows.Forms.dll', '/r:System.Drawing.dll', '/r:System.Security.dll', '/r:System.Web.Extensions.dll'
$app  = Join-Path $obj 'SgiAvisos.exe'
$ico  = Join-Path $obj 'sgi-avisos.ico'

# 1ª passada sem ícone, só para o próprio app desenhar o .ico; 2ª com o ícone.
& $csc /nologo /target:winexe /optimize+ "/out:$app" @refs (Join-Path $root 'SgiAvisos.cs')
if ($LASTEXITCODE) { throw "SgiAvisos.cs não compilou ($LASTEXITCODE)" }
& $app "--gerar-icone=$ico" | Out-Null
Start-Sleep -Milliseconds 300
if (-not (Test-Path $ico)) { throw 'Ícone não foi gerado' }
& $csc /nologo /target:winexe /optimize+ "/win32icon:$ico" "/out:$app" @refs (Join-Path $root 'SgiAvisos.cs')
if ($LASTEXITCODE) { throw "SgiAvisos.cs não compilou ($LASTEXITCODE)" }

$ver = if ((Get-Content (Join-Path $root 'SgiAvisos.cs') -Raw) -match 'Versao = "([^"]+)"') { $matches[1] } else { '0.0.0' }
$verSetup = if ((Get-Content (Join-Path $root 'Setup.cs') -Raw) -match 'AssemblyVersion\("(\d+\.\d+\.\d+)') { $matches[1] } else { '?' }
if ($ver -ne $verSetup) { throw "Versão diferente: SgiAvisos.cs $ver x Setup.cs $verSetup" }

$out = Join-Path $dist "Instalar-SGI-Avisos-$ver.exe"
& $csc /nologo /target:winexe /optimize+ "/win32icon:$ico" "/out:$out" /r:System.Windows.Forms.dll "/resource:$app,SgiAvisos.exe" (Join-Path $root 'Setup.cs')
if ($LASTEXITCODE) { throw "Setup.cs não compilou ($LASTEXITCODE)" }
Get-Item $out | Select-Object FullName, Length
