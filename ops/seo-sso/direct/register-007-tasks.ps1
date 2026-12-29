# Explicit, isolated lifecycle setup. Dry-run unless -Apply.
[CmdletBinding()]
param(
  [Parameter(Mandatory)][string]$NodeExe,
  [Parameter(Mandatory)][string]$CloudflaredExe,
  [Parameter(Mandatory)][string]$RuntimeDir,
  [Parameter(Mandatory)][string]$PrivateConfig,
  [Parameter(Mandatory)][string]$TunnelTokenFile,
  [switch]$Apply
)
$ErrorActionPreference = 'Stop'
$gatewayName = 'Andy-SEO-Direct-007-Gateway'
$tunnelName = 'Andy-SEO-Direct-007-Tunnel'
foreach($p in @($NodeExe,$CloudflaredExe,$PrivateConfig,$TunnelTokenFile,(Join-Path $RuntimeDir 'run.mjs'))) {
  if(!(Test-Path -LiteralPath $p -PathType Leaf)){throw "Missing required file: $p"}
  if($p.Contains('"')){throw 'Invalid quote in path'}
}
if(!(Test-Path -LiteralPath $RuntimeDir -PathType Container)){throw 'Missing runtime directory'}
$c = Get-Content -Raw -LiteralPath $PrivateConfig | ConvertFrom-Json
if($c.port -ne 4368 -or $c.upstream -ne 4351){throw 'Unexpected gateway/upstream port'}
foreach($p in @($c.ticketPublicFile,$c.controlPublicFile,$c.bearerFile,$c.proofFile)){
  if(!(Test-Path -LiteralPath $p -PathType Leaf)){throw 'Missing key or proof file'}
}
# Never overwrite a running/shared task; updates require separate reviewed remove/recreate.
foreach($name in @($gatewayName,$tunnelName)){
  if(Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue){throw "Existing task $name; stop and inspect before change"}
}
$nodeArgs = '"' + (Join-Path $RuntimeDir 'run.mjs') + '" "' + $PrivateConfig + '"'
$cfArgs = 'tunnel --protocol http2 --no-autoupdate run --token-file "' + $TunnelTokenFile + '"'
if(!$Apply){
  Write-Output 'Dry-run: two new isolated tasks, loopback 4368 -> native 4351, HTTP2 tunnel. No service was changed.'
  return
}
# All private files/directories must already have restricted ACL granting SYSTEM;
# never broaden permissions here. Node and connector run as independent tasks.
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$trigger=New-ScheduledTaskTrigger -AtStartup
$settings=New-ScheduledTaskSettingsSet -StartWhenAvailable -RestartCount 99 -RestartInterval (New-TimeSpan -Minutes 1) -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew
try{
  Register-ScheduledTask -TaskName $gatewayName -Action (New-ScheduledTaskAction -Execute $NodeExe -Argument $nodeArgs -WorkingDirectory $RuntimeDir) -Principal $principal -Trigger $trigger -Settings $settings | Out-Null
  Register-ScheduledTask -TaskName $tunnelName -Action (New-ScheduledTaskAction -Execute $CloudflaredExe -Argument $cfArgs -WorkingDirectory $RuntimeDir) -Principal $principal -Trigger $trigger -Settings $settings | Out-Null
}catch{
  # Registration was guarded against pre-existing tasks; remove only these newly-created entries.
  foreach($name in @($gatewayName,$tunnelName)){if(Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue){Unregister-ScheduledTask -TaskName $name -Confirm:$false}}
  throw
}
Write-Output 'Registered both independent startup tasks, not started. Start gateway, verify signed control, then start tunnel during approved canary.'
