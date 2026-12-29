$ErrorActionPreference='Stop'
$root=$env:GITHUB_WORKSPACE;$fixture=$PSScriptRoot
$repo=Join-Path $env:RUNNER_TEMP 'umami-pinned-source'
$pgdata=Join-Path $env:RUNNER_TEMP 'analytics-synthetic-pg'
$extract=Join-Path $env:RUNNER_TEMP 'analytics-native-extract'
$out=Join-Path $root 'artifact-out'
$pin='4ec811d74d063710dc8f1785b629e8f02fe2c92b'
if($env:RUNNER_OS -ne 'Windows' -or $env:RUNNER_ARCH -ne 'X64'){throw 'platform'}
if((node --version).Trim() -ne 'v22.24.0'){throw 'Node toolchain'}
$pnpmTool=Join-Path $env:RUNNER_TEMP 'official-pnpm-tool'
npm install --prefix $pnpmTool --ignore-scripts --save-exact pnpm@12.3.4 --registry https://registry.npmjs.org/
if($LASTEXITCODE -ne 0){throw 'pnpm official install'}
$pnpmEntry=Join-Path $pnpmTool 'node_modules\pnpm\bin\pnpm.mjs'
$pnpmExe=Join-Path $pnpmTool 'node_modules\@pnpm\exe.win32-x64\pnpm.exe'
if(!(Test-Path $pnpmEntry) -or !(Test-Path $pnpmExe)){throw 'official native pnpm dependency absent'}
$env:COREPACK_ENABLE_NETWORK='0'
if((node $pnpmEntry --version).Trim() -ne '12.3.4'){throw 'pnpm toolchain'}
$shim=Join-Path $pnpmTool 'shim'
New-Item -ItemType Directory $shim|Out-Null
[IO.File]::WriteAllText((Join-Path $shim 'pnpm.cmd'),('@echo off'+[Environment]::NewLine+'node "'+$pnpmEntry+'" %*'+[Environment]::NewLine),[Text.Encoding]::ASCII)
$env:Path=$shim+';'+$env:Path
if(!(Test-Path "$env:PGBIN\pg_ctl.exe")){throw 'runner PostgreSQL absent'}
git clone -c core.autocrlf=false --depth 1 --branch v3.5.1 https://github.com/umami-software/umami.git $repo
if($LASTEXITCODE -ne 0){throw 'clone'}
Push-Location $repo
$pgStarted=$false
function Secret { [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant() }
try {
 if((git rev-parse HEAD).Trim() -ne $pin){throw 'upstream SHA'}
 if((Get-FileHash pnpm-lock.yaml).Hash -ne '4C20339AD7B773574DBEE36909A179B7F929917E59DD26AAC0C3577EDA0080CD'){throw 'lock SHA'}
 git apply --check "$fixture\locale.patch"
 if($LASTEXITCODE -ne 0){throw 'locale patch'}
 git apply "$fixture\locale.patch"
 if((Get-FileHash public\intl\messages\zh-CN.json).Hash -ne '3D19713D76030ED6928C8936F210912C1408C7D721C742653AF6611672D1D425'){throw 'locale SHA'}
 New-Item -ItemType Directory src\app\api\auth\andy-launch | Out-Null
 Copy-Item "$fixture\native-launch-route.ts" src\app\api\auth\andy-launch\route.ts
 $n=Get-Content next.config.ts -Raw;$n=$n.Replace('    useTypeScriptCli: true,','    useTypeScriptCli: true,'+"`n"+'    cpus: 2,');[IO.File]::WriteAllText((Join-Path $repo 'next.config.ts'),$n,[Text.UTF8Encoding]::new($false))
 node $pnpmEntry install --frozen-lockfile --ignore-scripts --registry https://registry.npmjs.org/
 if($LASTEXITCODE -ne 0){throw 'dependency install'}
 if((Get-FileHash pnpm-lock.yaml).Hash -ne '4C20339AD7B773574DBEE36909A179B7F929917E59DD26AAC0C3577EDA0080CD'){throw 'lock changed'}
 $pgpw=Secret;$secret=Secret;$hmac=Secret
 foreach($v in @($pgpw,$secret,$hmac)){Write-Output "::add-mask::$v"}
 $pw=Join-Path $env:RUNNER_TEMP 'analytics-synthetic-pw.txt';[IO.File]::WriteAllText($pw,$pgpw,[Text.Encoding]::ASCII)
 & "$env:PGBIN\initdb.exe" -D $pgdata -U native_uat -A scram-sha-256 --pwfile=$pw -E UTF8 --locale=C
 if($LASTEXITCODE -ne 0){throw 'pg init'}
 Remove-Item $pw -Force
 & "$env:PGBIN\pg_ctl.exe" start -D $pgdata -l (Join-Path $env:RUNNER_TEMP 'analytics-synthetic-pg.log') -o "-h 127.0.0.1 -p 55446 -c shared_buffers=64MB -c max_connections=10" -w -t 30
 if($LASTEXITCODE -ne 0){throw 'pg start'};$pgStarted=$true
 $listen=@(Get-NetTCPConnection -State Listen -LocalPort 55446)
 if($listen.Count -ne 1 -or $listen[0].LocalAddress -ne '127.0.0.1'){throw 'pg listener'}
 $env:PGPASSWORD=$pgpw
 & "$env:PGBIN\createdb.exe" -w -h 127.0.0.1 -p 55446 -U native_uat umami_uat
 if($LASTEXITCODE -ne 0){throw 'pg db'}
 $env:DATABASE_URL="postgresql://native_uat:$pgpw@127.0.0.1:55446/umami_uat";$env:APP_SECRET=$secret
 $env:SKIP_BUILD_GEO='1';$env:NEXT_TELEMETRY_DISABLED='1';$env:NODE_OPTIONS='--max-old-space-size=5120';$env:CI='1'
 node $pnpmEntry run build
 if($LASTEXITCODE -ne 0){throw 'native build'}
 node node_modules/typescript/bin/tsc --noEmit
 if($LASTEXITCODE -ne 0){throw 'typecheck'}
 $runtime=Join-Path $repo '.next\standalone'
 if(!(Test-Path "$runtime\server.js")){throw 'standalone'}
 foreach($item in @(@{src="$repo\public";dst="$runtime\public"},@{src="$repo\.next\static";dst="$runtime\.next\static"})){
   if(!(Test-Path $item.dst)){Copy-Item $item.src $item.dst -Recurse}
 }
 New-Item -ItemType Directory $out | Out-Null
 $files=Get-ChildItem $runtime -Recurse -Force -File
 if($files|Where-Object {$_.Name -match '^\.env($|\.)|\.dpapi$|\.key$|\.pem$|\.sqlite$|\.dump$'}){throw 'forbidden artifact file'}
 # Reject absolute or escaping reparse targets before archiving; no host-specific dependency path.
 foreach($link in (Get-ChildItem $runtime -Recurse -Force -Attributes ReparsePoint)){
   $target=[string]$link.Target
   if(!$target -or [IO.Path]::IsPathRooted($target)){throw 'nonportable link'}
   $resolved=[IO.Path]::GetFullPath((Join-Path (Split-Path $link.FullName -Parent) $target))
   if(!$resolved.StartsWith($runtime+[IO.Path]::DirectorySeparatorChar,[StringComparison]::OrdinalIgnoreCase)){throw 'escaping dependency link'}
 }
 # Random synthetic credentials must not be in archive content.
 $env:ARTIFACT_SCAN_DIR=$runtime;$env:ARTIFACT_SCAN_PG=$pgpw;$env:ARTIFACT_SCAN_SECRET=$secret;$env:ARTIFACT_SCAN_HMAC=$hmac
 node "$fixture\scan-artifact.mjs"
 if($LASTEXITCODE -ne 0){throw 'artifact scan failed'}
 Remove-Item Env:ARTIFACT_SCAN_DIR,Env:ARTIFACT_SCAN_PG,Env:ARTIFACT_SCAN_SECRET,Env:ARTIFACT_SCAN_HMAC
 $archive=Join-Path $out 'umami-native-windows-x64.tar.gz'
 tar.exe -czf $archive -C $runtime .
 if($LASTEXITCODE -ne 0){throw 'archive'}
 if((Get-Item $archive).Length -gt 400MB){throw 'artifact storage limit'}
 New-Item -ItemType Directory $extract | Out-Null
 tar.exe -xzf $archive -C $extract
 if($LASTEXITCODE -ne 0 -or !(Test-Path "$extract\server.js")){throw 'extract'}
  $fileManifestBefore=Get-ChildItem $extract -Recurse -Force -File|Sort-Object FullName|ForEach-Object { "{0}  {1}" -f (Get-FileHash -LiteralPath $_.FullName).Hash.ToLowerInvariant(),($_.FullName.Substring($extract.Length+1).Replace('\','/')) }
 $env:UMAMI_SRC=$repo;$env:UMAMI_EXTRACT=$extract;$env:ANDY_NATIVE_LAUNCH_HMAC=$hmac
 $env:ANDY_NATIVE_LAUNCH_USER_ID=[guid]::NewGuid().ToString();$env:ANDY_TEST_SITE_ID=[guid]::NewGuid().ToString();$env:ANDY_TEST_OTHER_SITE_ID=[guid]::NewGuid().ToString()
 $env:ANDY_TEST_PGBIN=$env:PGBIN
 $env:DISABLE_TELEMETRY='1';$env:DISABLE_UPDATES='1';$env:PRIVATE_MODE='1'
 node "$fixture\run-native-test.mjs"
 if($LASTEXITCODE -ne 0){throw 'extracted runtime UAT'}
 Copy-Item "$fixture\actual-native-evidence.json" "$out\native-evidence.json"
 Copy-Item "$fixture\actual-native-mfa-evidence.json" "$out\native-mfa-evidence.json"
 $manifest=Get-ChildItem $extract -Recurse -Force -File|Sort-Object FullName|ForEach-Object { "{0}  {1}" -f (Get-FileHash -LiteralPath $_.FullName).Hash.ToLowerInvariant(),($_.FullName.Substring($extract.Length+1).Replace('\','/')) }
 if(Compare-Object $fileManifestBefore $manifest){throw "runtime changed during UAT"}
 $manifest|Set-Content "$out\file-sha256.txt" -Encoding utf8
 [ordered]@{scope='public generic native code, no production data or credentials';upstream=$pin;lockSha256=(Get-FileHash pnpm-lock.yaml).Hash;platform='win32-x64';node=(node --version).Trim();pnpm=(node $pnpmEntry --version).Trim();postgres=(& "$env:PGBIN\postgres.exe" --version);archiveBytes=(Get-Item $archive).Length;archiveSha256=(Get-FileHash $archive).Hash;fileManifestSha256=(Get-FileHash "$out\file-sha256.txt").Hash;buildAndExtractedUat='PASS'}|ConvertTo-Json|Set-Content "$out\manifest.json" -Encoding utf8
}finally{
 if($pgStarted -and (Test-Path "$pgdata\postmaster.pid")){& "$env:PGBIN\pg_ctl.exe" stop -D $pgdata -m fast -w -t 30}
 foreach($n in 'PGPASSWORD','DATABASE_URL','APP_SECRET','ANDY_NATIVE_LAUNCH_HMAC','ANDY_NATIVE_LAUNCH_USER_ID','ANDY_TEST_SITE_ID','ANDY_TEST_OTHER_SITE_ID'){Remove-Item "Env:$n" -ErrorAction SilentlyContinue}
 if(Test-Path $pgdata){Remove-Item $pgdata -Recurse -Force}
 Pop-Location
}
