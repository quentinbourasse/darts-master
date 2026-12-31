# Lance le contrôle PHP/PDO dans Docker Desktop en mode conteneurs Linux.
$ErrorActionPreference = 'Stop'

function Invoke-Docker {
    docker @args
    if ($LASTEXITCODE -ne 0) {
        throw "Docker a renvoyé le code $LASTEXITCODE."
    }
}

$repo = Split-Path -Parent $PSScriptRoot
$testName = 'darts-pdo-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
$secretDir = Join-Path ([System.IO.Path]::GetTempPath()) $testName
$passwordFile = Join-Path $secretDir 'mysql-password'
$configFile = Join-Path $secretDir 'database.json'
$database = 'darts_master_test'
$username = 'darts_test'
$password = [guid]::NewGuid().ToString('N')
$networkCreated = $false
$mysqlStarted = $false

try {
    [void][System.IO.Directory]::CreateDirectory($secretDir)
    [System.IO.File]::WriteAllText($passwordFile, $password)
    $config = @{
        host = 'mysql'
        port = 3306
        database = $database
        user = $username
        password = $password
    } | ConvertTo-Json
    [System.IO.File]::WriteAllText($configFile, $config)

    Invoke-Docker network create --internal $testName | Out-Null
    $networkCreated = $true
    Invoke-Docker run --detach --name $testName --network $testName --network-alias mysql `
        --env MYSQL_RANDOM_ROOT_PASSWORD=yes --env "MYSQL_DATABASE=$database" `
        --env "MYSQL_USER=$username" --env MYSQL_PASSWORD_FILE=/run/secrets/mysql-password `
        --mount "type=bind,source=$passwordFile,target=/run/secrets/mysql-password,readonly" `
        mysql:8.4 | Out-Null
    $mysqlStarted = $true

    $deadline = (Get-Date).AddSeconds(120)
    do {
        docker exec $testName sh -c 'mysqladmin --protocol=TCP -h 127.0.0.1 --silent ping >/dev/null 2>&1'
        $ready = $LASTEXITCODE -eq 0
        if (-not $ready) {
            if ((Invoke-Docker inspect --format '{{.State.Running}}' $testName) -ne 'true') {
                throw 'Le conteneur MySQL est arrêté.'
            }
            Start-Sleep -Seconds 2
        }
    } until ($ready -or (Get-Date) -ge $deadline)
    if (-not $ready) {
        throw 'MySQL est indisponible après 120 secondes.'
    }

    $connector = Join-Path $repo 'src/api/Database.php'
    $check = Join-Path $PSScriptRoot 'check_mysql_pdo.php'
    Invoke-Docker run --rm --network $testName `
        --env DARTS_DB_CONFIG=/run/secrets/database.json `
        --mount "type=bind,source=$configFile,target=/run/secrets/database.json,readonly" `
        --mount "type=bind,source=$connector,target=/app/src/api/Database.php,readonly" `
        --mount "type=bind,source=$check,target=/app/scripts/check_mysql_pdo.php,readonly" `
        php:8.4-cli sh -ec 'docker-php-ext-install pdo_mysql >/dev/null && php /app/scripts/check_mysql_pdo.php'
} finally {
    if ($mysqlStarted) {
        docker rm --force --volumes $testName | Out-Null
        if ($LASTEXITCODE -ne 0) {
            Write-Warning "Le conteneur $testName reste à supprimer."
        }
    }
    if ($networkCreated) {
        docker network rm $testName | Out-Null
        if ($LASTEXITCODE -ne 0) {
            Write-Warning "Le réseau $testName reste à supprimer."
        }
    }
    [System.IO.File]::Delete($passwordFile)
    [System.IO.File]::Delete($configFile)
    if ([System.IO.Directory]::Exists($secretDir)) {
        [System.IO.Directory]::Delete($secretDir)
    }
}
