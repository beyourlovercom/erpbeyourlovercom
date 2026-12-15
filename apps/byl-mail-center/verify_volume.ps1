# Run locally as elevated administrator only. No secret output.
param([switch]$WriteProof)
$ErrorActionPreference='Stop'
$r='E:\ai\007mailcenter'
$img=Join-Path $r 'storage\mail.vhdx'
$mount=Join-Path $r 'storage\mounted'
$guid='\\?\Volume{9b307f71-2349-4593-bbc1-89969a09afc2}\'
$image=Get-DiskImage -ImagePath $img
$disks=@($image | Get-Disk)
if(-not $image.Attached -or $disks.Count -ne 1 -or $disks[0].IsBoot -or $disks[0].IsSystem){throw 'Exact isolated VHDX required'}
$part=@($disks[0] | Get-Partition | Where-Object {$_.DriveLetter -eq 'M' -and $_.AccessPaths -contains ($mount+'\')})
if($part.Count -ne 1){throw 'Expected dedicated mount missing'}
$v=$part[0] | Get-Volume
if($v.UniqueId -ne $guid){throw 'Unexpected volume GUID'}
$b=Get-BitLockerVolume -MountPoint 'M:'
if($b.VolumeStatus -ne 'FullyEncrypted' -or $b.ProtectionStatus -ne 'On' -or $b.LockStatus -ne 'Unlocked' -or $b.EncryptionMethod -ne 'XtsAes256'){throw 'Permanent volume encryption gate blocked'}
if(@($b.KeyProtector | Where-Object {$_.KeyProtectorType -eq 'RecoveryPassword'}).Count -lt 1){throw 'Recovery protector required'}
if($WriteProof){
    $p=Join-Path $r 'config\volume-proof.json'
    $tmp=Join-Path $r ('config\volume-proof-'+[Guid]::NewGuid().ToString('N')+'.tmp')
    $value=[ordered]@{volume=$guid;protected=$true;encrypted=$true;method='XtsAes256';unlocked=$true;checked_at=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()}
    [IO.File]::WriteAllText($tmp,($value|ConvertTo-Json -Compress),(New-Object Text.UTF8Encoding($false)))
    if(Test-Path -LiteralPath $p){
        $backup=$tmp+'.previous'
        try{[IO.File]::Replace($tmp,$p,$backup)}finally{if(Test-Path -LiteralPath $backup){Remove-Item -LiteralPath $backup}}
    }else{[IO.File]::Move($tmp,$p)}
}
'PERMANENT_VOLUME_PROTECTION_PASS'