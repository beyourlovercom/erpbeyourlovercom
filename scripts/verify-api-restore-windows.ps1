# Run only on a disposable GitHub-hosted Windows runner.
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
if ($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:RUNNER_OS -ne 'Windows') {
    throw 'Windows restore fixture requires a disposable GitHub-hosted runner.'
}
$code = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$php = (Get-Command php.exe -ErrorAction Stop).Source
$mysql = Get-Command mysqld.exe -ErrorAction SilentlyContinue
if ($mysql) {
    $bin = Split-Path $mysql.Source
} else {
    $candidates = @(Get-ChildItem (Join-Path $env:ProgramFiles 'MySQL') -Recurse -Filter mysqld.exe -File -ErrorAction SilentlyContinue | Sort-Object FullName -Descending)
    if ($candidates.Count -eq 0) { throw 'Preinstalled native MySQL not found.' }
    $bin = $candidates[0].Directory.FullName
}
foreach ($exe in @('mysqld.exe','mysql.exe','mysqldump.exe','mysqladmin.exe')) {
    if (!(Test-Path -LiteralPath (Join-Path $bin $exe) -PathType Leaf)) { throw 'Incomplete native MySQL installation.' }
}
$mysqld = Join-Path $bin 'mysqld.exe'
$version = & $mysqld --version
if ($LASTEXITCODE -ne 0 -or $version -notmatch '\b8\.(0|4)\.') { throw 'Expected native MySQL 8.x.' }
Write-Output $version
$root = Join-Path $env:RUNNER_TEMP ('api-restore-test-'+[Guid]::NewGuid().ToString('N'))
$datadir = Join-Path $root 'mysql-data'
$server = $null
$pw = [Guid]::NewGuid().ToString('N')+[Guid]::NewGuid().ToString('N')
Write-Output "::add-mask::$pw"
$port = 0
try {
    New-Item -ItemType Directory -Path $datadir | Out-Null
    New-Item -ItemType File -Path (Join-Path $root 'synthetic-only') | Out-Null
    foreach ($candidate in 43181..43200) {
        $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,$candidate)
        try { $listener.Start(); $port = $candidate; break } catch {} finally { $listener.Stop() }
    }
    if ($port -eq 0) { throw 'No isolated test port.' }
    $basedir = Split-Path $bin
    $common = @('--no-defaults',('--basedir="{0}"' -f $basedir),('--datadir="{0}"' -f $datadir))
    $init = Start-Process -FilePath $mysqld -ArgumentList ($common+@('--initialize-insecure','--console')) -Wait -PassThru -NoNewWindow -RedirectStandardOutput "$root\init.out" -RedirectStandardError "$root\init.err"
    if ($init.ExitCode -ne 0) { throw 'Synthetic MySQL initialization failed.' }
    $initFile = Join-Path $root 'init.sql'
    [IO.File]::WriteAllText($initFile, "ALTER USER 'root'@'localhost' IDENTIFIED BY '$pw';"+[Environment]::NewLine, [Text.UTF8Encoding]::new($false))
    $args = $common+@('--bind-address=127.0.0.1',"--port=$port",('--init-file="{0}"' -f $initFile),'--skip-log-bin','--mysqlx=OFF','--local-infile=0','--event-scheduler=OFF','--console')
    $server = Start-Process -FilePath $mysqld -ArgumentList $args -PassThru -NoNewWindow -RedirectStandardOutput "$root\server.out" -RedirectStandardError "$root\server.err"
    $env:MYSQL_PWD = $pw
    $client = Join-Path $bin 'mysql.exe'
    $clientArgs = @('--no-defaults','--protocol=TCP','--host=127.0.0.1',"--port=$port",'-uroot','--connect-timeout=2','-N','-B')
    $ready = $false
    for ($i=0; $i -lt 80; $i++) {
        if ($server.HasExited) { throw 'Synthetic MySQL exited.' }
        $reply = & $client @clientArgs -e 'SELECT @@datadir' 2>$null
        if ($LASTEXITCODE -eq 0 -and $reply -and ([IO.Path]::GetFullPath([string]$reply).TrimEnd('\','/') -ieq [IO.Path]::GetFullPath($datadir).TrimEnd('\','/'))) {
            $ready = $true; break
        }
        Start-Sleep -Milliseconds 500
    }
    if (!$ready) { throw 'Synthetic MySQL identity not verified.' }
    Remove-Item -LiteralPath $initFile -Force
    $env:API_RESTORE_TEST_ROOT = $root
    $env:API_RESTORE_TEST_CODE = $code
    $env:API_RESTORE_TEST_VENDOR = Join-Path $code 'vendor'
    $env:API_RESTORE_TEST_PORT = [string]$port
    $env:API_RESTORE_TEST_PASSWORD = $pw
    $env:API_RESTORE_TEST_MYSQL_BIN = $bin
    & $php -d zend.exception_ignore_args=1 (Join-Path $code 'scripts\verify-api-restore-native.php')
    if ($LASTEXITCODE -ne 0) { throw 'Windows native credential-isolation fixture failed.' }
} finally {
    if ($server -and !$server.HasExited) {
        try {
            & (Join-Path $bin 'mysqladmin.exe') --no-defaults --protocol=TCP --host=127.0.0.1 "--port=$port" -uroot --connect-timeout=2 shutdown 2>$null
            $server.WaitForExit(15000) | Out-Null
        } catch {}
        if (!$server.HasExited) { Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue }
    }
    Remove-Item Env:\MYSQL_PWD,Env:\API_RESTORE_TEST_PASSWORD -ErrorAction SilentlyContinue
    if ((Test-Path (Join-Path $root 'synthetic-only')) -and (Split-Path $root -Leaf) -like 'api-restore-test-*') {
        Remove-Item -LiteralPath $root -Recurse -Force -ErrorAction SilentlyContinue
    }
}
