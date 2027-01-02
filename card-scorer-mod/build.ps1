param(
  [Parameter(Mandatory)][string]$Dotnet,
  [string]$Game = 'C:\Program Files (x86)\Steam\steamapps\common\Slay the Spire 2'
)
$ErrorActionPreference = 'Stop'
$data = Join-Path $Game 'data_sts2_windows_x86_64'
$csc = Get-ChildItem (Join-Path (Split-Path $Dotnet) 'sdk') -Recurse -Filter csc.dll | Select-Object -First 1
$refs = Get-ChildItem $data -Filter *.dll | Where-Object { $_.Name -match '^(System\.|Microsoft\.CSharp|netstandard|mscorlib|GodotSharp|0Harmony|sts2\.)' -and $_.Name -notmatch 'Native' } | ForEach-Object { '/r:"' + $_.FullName + '"' }
$out = Join-Path $PSScriptRoot 'dist'
New-Item -ItemType Directory -Force $out | Out-Null
$rsp = Join-Path $out 'build.rsp'
(@('/noconfig', '/nostdlib+', '/target:library', '/langversion:latest', '/nullable:enable', '/optimize+', '/utf8output', '/codepage:65001', ('/out:"' + (Join-Path $out 'CardScorer.dll') + '"')) + $refs + (Get-ChildItem (Join-Path $PSScriptRoot 'src') -Recurse -Filter *.cs | ForEach-Object { '"' + $_.FullName + '"' })) | Set-Content $rsp -Encoding UTF8
& $Dotnet $csc.FullName "@$rsp"
$code = $LASTEXITCODE
Remove-Item $rsp
if ($code -ne 0) { throw "build failed: $code" }
Copy-Item (Join-Path $PSScriptRoot 'CardScorer.json') $out -Force
Get-ChildItem $out | ForEach-Object { "$($_.Name) $($_.Length)" }
