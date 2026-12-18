<?php

namespace Deployer;

use Deployer\Exception\GracefulShutdownException;

require 'recipe/common.php';
require_once __DIR__ . '/ps_base.php';

// set('dotenv', '{{current_path}}/.env');
set('keep_releases', 5);
set('writable_mode', 'chmod');
set('remote_db_backup_path', '/container/backups/containers/latest/databases/');
set('deploy_path', '/container/application');
set('current_path', '/container/application/public');
set('identity_file', '~/.ssh/id_rsa');
set('upgrade_path', '/container/application/upgrade');
set('shared_path', '/container/application/shared');
set('sitehost_restart_mode', 'container'); //This can also be set to apache

// ==================================================================
// SiteHost

/**
 * Sitehost - this is the upgrade script from mysql 8 to 8.4
 * This will immediately make the changes to the environment
 */
task('sitehost:upgrade-mysql', function () {

    if (!askConfirmation('Are you sure you want to upgrade - this will immediately make the changes to the environment?')) {
        writeln('Ok, quitting.');
        throw new GracefulShutdownException('User aborted the deployment.');
    }

    //1) Export current
    writeln('mkdir to save contents - {{upgrade_path}}');
    run(" mkdir -p {{upgrade_path}}");
    writeln('Export using .env details');
    run("cd {{shared_path}} && export $(grep -v '^#' .env | xargs) && mysqldump -u \$SS_DATABASE_USERNAME -p\$SS_DATABASE_PASSWORD -h \$SS_DATABASE_SERVER --column-statistics=0 --no-tablespaces \$SS_DATABASE_NAME > {{upgrade_path}}/mysql8-backup.sql");
    writeln('Finished exporting db');

    //2) Set up new db fields
    $env_SS_DATABASE_SERVER = ask('SS_DATABASE_SERVER', 'mysql84');
    $env_SS_DATABASE_NAME = ask('SS_DATABASE_NAME');
    $env_SS_DATABASE_USERNAME = ask('SS_DATABASE_USERNAME');
    $env_SS_DATABASE_PASSWORD = ask('SS_DATABASE_PASSWORD');

    //3) Import into new db
    writeln('Import db into new '.$env_SS_DATABASE_SERVER.' - '.$env_SS_DATABASE_NAME);
    run("mysql -u ".$env_SS_DATABASE_USERNAME." -p'".$env_SS_DATABASE_PASSWORD."' -h ".$env_SS_DATABASE_SERVER." ".$env_SS_DATABASE_NAME." < {{upgrade_path}}/mysql8-backup.sql");

    //4) make backup of .env and update .env file
    writeln('Backup current .env to {{upgrade_path}}/.env.backup');
    run('cp {{shared_path}}/.env {{upgrade_path}}/.env.backup');
    writeln('Overwrite .env with new db details');
    run('sed -i "s/SS_DATABASE_SERVER=\".*\"/SS_DATABASE_SERVER=\"'.$env_SS_DATABASE_SERVER.'\"/g" {{shared_path}}/.env');
    run('sed -i "s/SS_DATABASE_NAME=\".*\"/SS_DATABASE_NAME=\"'.$env_SS_DATABASE_NAME.'\"/g" {{shared_path}}/.env');
    run('sed -i "s/SS_DATABASE_USERNAME=\".*\"/SS_DATABASE_USERNAME=\"'.$env_SS_DATABASE_USERNAME.'\"/g" {{shared_path}}/.env');
    run('sed -i "s/SS_DATABASE_PASSWORD=\".*\"/SS_DATABASE_PASSWORD=\"'.$env_SS_DATABASE_PASSWORD.'\"/g" {{shared_path}}/.env');
    writeln('Finshed - go test website - if there are issues, rollback using dep sitehost:upgrade-mysql:rollback to swap .env files back');
});

/**
 * Sitehost - Roll back to old .env
 */
task('sitehost:upgrade-mysql:rollback', function () {
    run('cp {{upgrade_path}}/.env.backup {{shared_path}}/.env');
});

/**
 * Sitehost
 */
task('sitehost:symlink', function () {
    //If the public folder is a directory and not a symlink, then we need to remove it
    //This should only happen on creation of a server
    if (test('[ ! -L {{current_path}} ] && [ -d {{current_path}} ]')) {
        writeln('Public web root is a Directory - So we can symlink this on deployment');
        run('rm -rf {{current_path}}');
    } else {
        writeln('Public web root is a symlink - skipping');
    }
});

/**
 * Sitehost
 */
task('sitehost:listreleases', function () {
    if (test('[ -d ~/container/application/releases ]')) {
        run('ls ~/container/application/releases', ['real_time_output' => true]);
    } else {
        writeln('No releases yet - skipping');
    }
});

task('sitehost:prepare', [
    'sitehost:symlink',
    'sitehost:ssh',
    'sitehost:phpconfig',
    'sitehost:listreleases'
]);


//deploy post Sitehost major upgrade
task('sitehost:prepare:deploy', [
    'sitehost:prepare',
    'deploy'
]);

//Future default .env file based on inputs, this might need to be in "first"
//TODO: Set up sitehost container via api

/**
 * Silverstripe configuration
 */
set('shared_assets', function () {
    if (test('[ -d {{deploy_path}}/release/public ]') || test('[ -d {{deploy_path}}/shared/public ]')) {
        return 'public/assets';
    }
    return 'assets';
});

// Shared files/dirs between deploys
set('shared_dirs', [
    '{{shared_assets}}'
]);

//if ss3 project use _ss_environment.php
set('shared_files', ['.env']);

// Silverstripe writable dirs
set('writable_dirs', [
    '{{shared_assets}}'
]);

/**
 * Resolve SilverStripe CLI command (CLI first)
 */
set('silverstripe_cli_base', function () {

    // Test legacy cli-script locations first to preserve current behaviour
    $paths = [
        'framework/cli-script.php',
        'vendor/silverstripe/framework/cli-script.php'
    ];

    foreach ($paths as $path) {
        $full = '{{release_path}}/' . $path;

        if (test('[ -f ' . $full . ' ]')) {
            return '{{bin/php}} ' . $full;
        }
    }

    //Silverstripe 6 must use this
    $sake = '{{release_path}}/vendor/bin/sake';
    if (test('[ -f ' . $sake . ' ]')) {
        return '{{bin/php}} ' . $sake;
    }
    
    throw new \RuntimeException('No valid dev/build CLI script found');
});

/**
 * Helper tasks
 */
task('silverstripe:build', function () {
    $cli = get('silverstripe_cli_base');

    if (str_contains($cli, 'sake')) {
        run($cli . ' db:build');
    } else {
        run($cli . ' /dev/build');
    }
})->desc('Run /dev/build');
task('silverstripe:buildflush', function () {
   $cli = get('silverstripe_cli_base');

    if (str_contains($cli, 'sake')) {
        run($cli . ' db:build --flush');
    } else {
        run($cli . ' /dev/build flush=all');
    }
})->desc('Run /dev/build?flush=all');

/**
 * If deploy to production, then ask to be sure
 */
task('confirm', function () {
    if (!askConfirmation('Are you sure you want to deploy to production?')) {
        writeln('Ok, quitting.');
        throw new GracefulShutdownException('User aborted the deployment.');

    }
})->select('stage=prod');

// ==================================================================
// Environment Sync

set('local_path', '/var/www/html');
set('local_assets_path', function () {
    $path = rtrim(get('local_path'), '/');
    return $path . (testLocally('[ -d ' . escapeshellarg($path . '/public') . ' ]') ? '/public/assets/' : '/assets/');
});
set('remote_assets_path', '{{shared_path}}/{{shared_assets}}/');
set('remote_assets_backup_path', '{{remote_backups_path}}/latest/application/shared/{{shared_assets}}/');

/**
 * Run the MySQL client with the target environment's SilverStripe credentials.
 * Local SS_DATABASE_* values come from the Docker Compose web container.
 */
function silverstripeDatabaseCommand($operation, $remote = false)
{
    $script = <<<'PHP_SCRIPT'
require 'vendor/autoload.php';

if (!class_exists('SilverStripe\Core\EnvironmentLoader')) {
    throw new RuntimeException('Database sync requires SilverStripe 4 or later.');
}

(new \SilverStripe\Core\EnvironmentLoader())->loadFile($argv[2]);
$value = function ($name, $default = '') {
    $value = \SilverStripe\Core\Environment::getEnv($name);
    return $value === false || $value === null ? $default : (string) $value;
};

$name = $value('SS_DATABASE_NAME');
$user = $value('SS_DATABASE_USERNAME');
if ($name === '' || $user === '') {
    throw new RuntimeException('Set SS_DATABASE_NAME and SS_DATABASE_USERNAME in the Docker Compose web environment or .env before syncing.');
}
$name = $value('SS_DATABASE_PREFIX') . $name . $value('SS_DATABASE_SUFFIX');

if ($argv[1] === 'check') {
    exit(0);
}

$arguments = [
    '--host=' . $value('SS_DATABASE_SERVER', 'localhost'),
    '--port=' . $value('SS_DATABASE_PORT', '3306'),
    '--user=' . $user,
];

if ($argv[1] === 'export') {
    $command = array_merge(['mysqldump'], $arguments, [
        '--single-transaction', '--quick', '--no-tablespaces', '--', $name,
    ]);
} elseif ($argv[1] === 'import') {
    $command = array_merge(['mysql'], $arguments, [$name]);
} else {
    throw new InvalidArgumentException('Unknown database sync operation.');
}

// Keep the password out of command arguments and Deployer output.
putenv('MYSQL_PWD=' . $value('SS_DATABASE_PASSWORD'));
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start the MySQL client.');
}
exit(proc_close($process));
PHP_SCRIPT;

    $path = rtrim(get($remote ? 'current_path' : 'local_path'), '/');
    $envPath = $remote ? rtrim(get('shared_path'), '/') . '/.env' : $path . '/.env';

    return 'cd ' . escapeshellarg($path)
        . ' && php -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg($operation)
        . ' ' . escapeshellarg($envPath);
}

/**
 * Select a database dump from the chosen container backup, without using the live database.
 */
function silverstripeBackupDatabaseCommand()
{
    $path = rtrim(remoteBackupPath(get('remote_db_backup_path')), '/');
    $script = <<<'PHP_SCRIPT'
$root = $argv[1];
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && preg_match('/\.sql(?:\.gz)?$/i', $file->getFilename())) {
        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
}
natsort($files);
echo json_encode(array_values($files), JSON_THROW_ON_ERROR);
PHP_SCRIPT;

    $files = json_decode(run('php -r ' . escapeshellarg($script) . ' ' . escapeshellarg($path)), true, 512, JSON_THROW_ON_ERROR);
    if (empty($files)) {
        throw new \RuntimeException('No SQL backups found in ' . $path);
    }
    $file = count($files) === 1 ? $files[0] : askChoice('Choose a database backup to import', $files, 0);
    if (is_array($file)) {
        $file = reset($file);
    }
    if (!in_array($file, $files, true)) {
        throw new \InvalidArgumentException('Invalid database backup selected.');
    }

    writeln('<info>Restoring database backup: ' . $file . '</info>');
    return (str_ends_with(strtolower($file), '.gz') ? 'gzip -dc -- ' : 'cat -- ')
        . escapeshellarg($path . '/' . $file);
}

/**
 * Finish reading the source SQL before importing into the destination database.
 */
function silverstripeSyncDatabase($toRemote)
{
    runLocally(silverstripeDatabaseCommand('check'));
    if ($toRemote) {
        run(silverstripeDatabaseCommand('check', true));
    }

    $ssh = 'ssh -p ' . escapeshellarg((string) get('port', 22)) . ' '
        . escapeshellarg(get('remote_user') . '@' . get('hostname'));
    $remoteSource = $toRemote ? silverstripeDatabaseCommand('import', true) : silverstripeBackupDatabaseCommand();
    $remoteCommand = $ssh . ' ' . escapeshellarg($remoteSource);
    $localCommand = silverstripeDatabaseCommand($toRemote ? 'export' : 'import');
    $export = $toRemote ? $localCommand : $remoteCommand;
    $import = $toRemote ? $remoteCommand : $localCommand;

    $script = 'set -e; umask 077; dump=$(mktemp); trap \'rm -f "$dump"\' EXIT; '
        . '( ' . $export . ' ) > "$dump"; ( ' . $import . ' ) < "$dump"';
    runLocally('bash -o pipefail -c ' . escapeshellarg($script), ['timeout' => 1800]);
    writeln('<info>Database sync complete</info>');
}

task('syncfromremote', [
    'savefromremote:select-backup',
    'syncfromremote:confirm',
    'syncfromremote:db',
    'syncfromremote:assets',
]);

task('syncfromremote:confirm', function () {
    if (!askConfirmation('This will OVERWRITE your LOCAL database and assets with backup ' . get('remote_backup_name') . '. Continue?')) {
        throw new GracefulShutdownException('User aborted the sync.');
    }
});

task('syncfromremote:db', function () {
    silverstripeSyncDatabase(false);
});

task('syncfromremote:assets', function () {
    $localPath = rtrim(get('local_assets_path'), '/') . '/';
    $remotePath = get('remote_user') . '@' . get('hostname') . ':'
        . rtrim(remoteBackupPath(get('remote_assets_backup_path')), '/') . '/';
    $ssh = 'ssh -p ' . escapeshellarg((string) get('port', 22));
    runLocally('mkdir -p ' . escapeshellarg($localPath));
    runLocally(
        'rsync -avzP --delete -e ' . escapeshellarg($ssh) . ' '
        . escapeshellarg($remotePath) . ' ' . escapeshellarg($localPath),
        ['timeout' => 1800]
    );
});

task('synctoremote', [
    'synctoremote:confirm',
    'synctoremote:doubleconfirm',
    'sitehost:backup',
    'synctoremote:db',
    'synctoremote:assets',
]);

task('synctoremote:confirm', function () {
    $siteUrl = get('site_url', get('hostname'));
    $input = ask("This will OVERWRITE the REMOTE database and assets on {$siteUrl}. Type {$siteUrl} to confirm: ");
    if (trim($input) !== $siteUrl) {
        throw new GracefulShutdownException('User aborted the sync.');
    }
});

task('synctoremote:doubleconfirm', function () {
    if (!askConfirmation('Are you sure you want to sync your local environment to production?')) {
        throw new GracefulShutdownException('User aborted the sync.');
    }
})->select('stage=prod');

task('synctoremote:db', function () {
    silverstripeSyncDatabase(true);
});

task('synctoremote:assets', function () {
    $localPath = rtrim(get('local_assets_path'), '/') . '/';
    if (!testLocally('[ -d ' . escapeshellarg($localPath) . ' ]')) {
        throw new \RuntimeException('Local assets directory does not exist: ' . $localPath);
    }
    $remotePath = rtrim(get('remote_assets_path'), '/') . '/';
    $destination = get('remote_user') . '@' . get('hostname') . ':' . $remotePath;
    $ssh = 'ssh -p ' . escapeshellarg((string) get('port', 22));
    run('mkdir -p ' . escapeshellarg($remotePath));
    runLocally(
        'rsync -avzP --delete -e ' . escapeshellarg($ssh) . ' '
        . escapeshellarg($localPath) . ' ' . escapeshellarg($destination),
        ['timeout' => 1800]
    );
});

task('savefromremote', [
    'savefromremote:select-backup',
    'savefromremote:db',
    'savefromremote:assets'
]);

task('savefromremote:latest', [
    'sitehost:backup',
    'savefromremote:use-latest',
    'savefromremote:db',
    'savefromremote:assets'
]);

/**
 * Save DB from server.
 * Downloads database files from the selected backup.
 */
task('savefromremote:db', function () {
    $path = remoteBackupPath(get('remote_db_backup_path'));
    writeln('<info>Retrieving database backup from ' . $path . '</info>');
    runLocally(
        'rsync -aqzrP {{remote_user}}@{{alias}}:' . escapeshellarg($path) . ' ./from-remote/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

/**
 * Save Assets from server.
 * Downloads assets from the selected backup.
 */
task('savefromremote:assets', function () {
    $path = remoteBackupPath(get('remote_assets_backup_path'));
    writeln('<info>Downloading assets from ' . $path . '</info>');
    runLocally(
        'rsync -avhzrP {{remote_user}}@{{alias}}:' . escapeshellarg($path) . ' ./from-remote/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

/**
 * Load local assets to server
 * Makes a temporary copy of current live assets, rolls back to this if there is a transfer issue.
 */
task('loadtoremote:assets', function () {
    writeln('<info>Backing up remote assets to temporary directory</info>');
    writeln('<comment>Running mv assets/ assets-backup/</comment>');
    //Make assets directory if not exists
    run('mkdir -p {{remote_assets_path}}');
    run('mv {{remote_assets_path}} /container/application/shared/assets-backup');
    writeln('<info>Backup copy complete.</info>');
    writeln('<info>------------------------------------------------------------</info>');

    writeln('<info>Loading assets to SiteHost</info>');
    writeln('<comment>Running rsync command rsync -avP --delete {{local_assets_path}} {{remote_user}}@{{alias}}:{{remote_assets_path}}</comment>');
    //-a, –archive | -v, –verbose | -h, –human-readable | -z, –compress | r, –recursive | -P,  --partial and --progress
    runLocally('rsync -avP --delete /var/www/html/{{shared_assets}}/ {{remote_user}}@{{alias}}:{{remote_assets_path}}', ['timeout' => 1800]);
    writeln('<info>Sucessful transfer!</info>');

    writeln('<comment>Deleting /assets-backup/ from server</comment>');
    run('rm -rf /container/application/shared/assets-backup');

    writeln('<info>============================================================</info>');
    writeln('<info>Done!</info>');
    writeln('<info>============================================================</info>');
});

/**
 * Roll back if transfer failure
 */
fail('loadtoremote:assets', 'loadtoremote:assets:failed');

task('loadtoremote:assets:failed', function () {
    writeln('<info>Rolling back!</info>');
    run('mv /container/application/shared/assets-backup /container/application/shared/assets');
    writeln('<info>Succesfully rolled back assets to current live version.</info>');
});


// Tasks
desc('Deploy your project');
task('deploy', [
    'confirm',
    'sitehost:deploymentbackup',
    'deploy:prepare',
    'deploy:vendors',
    // TODO: check if required 'deploy:clear_paths',
    'silverstripe:buildflush',
    'deploy:publish',
    'sitehost:sync-config',
    'sitehost:restart'
]);


// before('deploy', 'what_branch');

// [Optional] If deploy fails automatically unlock.
after('deploy:failed', 'deploy:unlock');
