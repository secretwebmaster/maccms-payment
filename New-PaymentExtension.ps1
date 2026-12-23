param(
    [Parameter(Mandatory)][ValidatePattern('^[a-z][a-z0-9]{1,9}$')][string]$Gateway,
    [Parameter(Mandatory)][string]$DisplayName,
    [Parameter(Mandatory)][string]$OutputDirectory
)
$ErrorActionPreference = 'Stop'
if ($DisplayName -match "['<>\r\n]") { throw 'Unsupported display name characters' }
$Class = $Gateway.Substring(0, 1).ToUpperInvariant() + $Gateway.Substring(1)
$Target = New-Item -ItemType Directory -Force -Path $OutputDirectory
$Php = (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Wnpay.php') -Raw).Replace('Wnpay', $Class).Replace('wnpay', $Gateway).Replace('文尼支付', $DisplayName)
$Html = (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'wnpay.html') -Raw).Replace('wnpay', $Gateway).Replace('文尼支付', $DisplayName)
$Php | Set-Content -LiteralPath (Join-Path $Target.FullName "$Class.php") -Encoding utf8NoBOM
$Html | Set-Content -LiteralPath (Join-Path $Target.FullName "$Gateway.html") -Encoding utf8NoBOM

$Sql = (Get-Content -LiteralPath (Join-Path $PSScriptRoot 'install.sql') -Raw).Replace('wnpay', $Gateway)
$Sql | Set-Content -LiteralPath (Join-Path $Target.FullName 'install.sql') -Encoding utf8NoBOM
