# Run in a local elevated PowerShell console; never through a captured remote command.
$ErrorActionPreference='Stop'
$r='E:\ai\007mailcenter'
$p=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $p.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Elevated local administrator required'}
$svc=Get-CimInstance Win32_Service -Filter "Name='BYLMailCenter'"
if($svc.State -ne 'Stopped' -or $svc.StartMode -ne 'Disabled'){throw 'Service must remain disabled'}
$img=Get-DiskImage -ImagePath (Join-Path $r 'storage\mail.vhdx')
$disk=@($img | Get-Disk)
if(-not $img.Attached -or $disk.Count -ne 1 -or $disk[0].IsBoot -or $disk[0].IsSystem -or $disk[0].Size -ne 32GB){throw 'Exact isolated VHDX required'}
$part=@($disk[0] | Get-Partition | Where-Object {$_.DriveLetter -eq 'M' -and $_.AccessPaths -contains (Join-Path $r 'storage\mounted\')})
if($part.Count -ne 1 -or ($part[0] | Get-Volume).UniqueId -ne '\\?\Volume{9b307f71-2349-4593-bbc1-89969a09afc2}\'){throw 'Wrong volume'}
$bl=Get-BitLockerVolume -MountPoint 'M:'
if($bl.VolumeStatus -ne 'FullyDecrypted' -or $bl.ProtectionStatus -ne 'Off'){throw 'Existing encryption state; do not overwrite'}
if((Test-Path -LiteralPath 'M:\data') -or (Test-Path -LiteralPath 'M:\keys')){throw 'Unexpected mail data or keys'}
Write-Host 'Only the dedicated empty BYL_MAIL_CENTER M: virtual disk will be encrypted.'
Write-Host 'Before proceeding, have a separate approved recovery vault available. Never save a recovery key on C:, D:, E: or M:.'
if((Read-Host 'Type BYL-MAIL-M to confirm local encryption') -ne 'BYL-MAIL-M'){throw 'Cancelled'}
$pw=Read-Host 'Enter a new strong volume unlock password (hidden input; retain it in your recovery vault)' -AsSecureString
try{
    if($pw.Length -lt 16){throw 'Use at least 16 characters'}
    Enable-BitLocker -MountPoint 'M:' -EncryptionMethod XtsAes256 -UsedSpaceOnly -PasswordProtector -Password $pw -ErrorAction Stop | Out-Null
    Add-BitLockerKeyProtector -MountPoint 'M:' -RecoveryPasswordProtector -ErrorAction Stop | Out-Null
}finally{$pw.Dispose()}
Write-Host 'Encryption started. Open Manage BitLocker, select BYL_MAIL_CENTER (M:), and back up the recovery key to the independent approved vault.'
Write-Host 'Do not paste any password or recovery key into ChatGPT. Keep the service disabled until protection and recovery custody are verified.'
Start-Process control.exe -ArgumentList '/name Microsoft.BitLockerDriveEncryption'