<?php

namespace Deployer;

require_once __DIR__ . '/ps_ssh.php';

set('sitehost_client_id', '969806');
set('php_config', []);
set('remote_backups_path', '/container/backups/containers');
set('remote_backup_name', 'latest');

/**
 * Synchronise optional per-host PHP settings without rewriting ps-custom.ini when
 * the configured values already match.
 *
 * Example host config:
 *   ->set('php_config', ['post_max_size' => '100M'])
 */
desc('Synchronise optional PHP configuration');
task('sitehost:sync-config', function () {
    $phpConfig = get('php_config');

    if (empty($phpConfig)) {
        writeln('<comment>No php_config set - skipping PHP config sync</comment>');
        return;
    }

    if (!is_array($phpConfig)) {
        throw new \InvalidArgumentException('php_config must be an associative array.');
    }

    foreach ($phpConfig as $key => $value) {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_.-]+$/', $key)) {
            throw new \InvalidArgumentException('php_config contains an invalid directive name.');
        }

        if (!is_scalar($value)) {
            throw new \InvalidArgumentException("php_config value for {$key} must be a scalar.");
        }

        $phpConfig[$key] = (string) $value;
    }

    $iniPath = '/container/config/php/conf.d/ps-custom.ini';
    $encodedConfig = base64_encode(json_encode($phpConfig, JSON_THROW_ON_ERROR));
    $syncScript = <<<'PHP'
$path = $argv[1];
$settings = json_decode(base64_decode($argv[2]), true);
$contents = is_file($path) ? file_get_contents($path) : '';

if ($contents === false) {
    fwrite(STDERR, "Unable to read {$path}\n");
    exit(1);
}

$updated = $contents;
$newline = strpos($contents, "\r\n") !== false ? "\r\n" : "\n";

foreach ($settings as $key => $value) {
    $pattern = '/^[ \t]*' . preg_quote($key, '/') . '[ \t]*=[ \t]*(.*?)[ \t]*$/m';
    preg_match_all($pattern, $updated, $matches);
    $currentValue = empty($matches[1]) ? null : trim(end($matches[1]));

    if ($currentValue === $value) {
        continue;
    }

    $line = $key . '=' . $value;
    if ($currentValue !== null) {
        $replacement = $line . ($newline === "\r\n" ? "\r" : '');
        $updated = preg_replace_callback($pattern, function () use ($replacement) {
            return $replacement;
        }, $updated);
    } else {
        if ($updated !== '' && substr($updated, -1) !== "\n") {
            $updated .= $newline;
        }
        $updated .= $line . $newline;
    }
}

if ($updated === $contents) {
    echo 'unchanged';
    exit(0);
}

$directory = dirname($path);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    fwrite(STDERR, "Unable to create {$directory}\n");
    exit(1);
}

if (file_put_contents($path, $updated, LOCK_EX) === false) {
    fwrite(STDERR, "Unable to write {$path}\n");
    exit(1);
}

echo 'changed';
PHP;

    $result = run(
        'php -r ' . escapeshellarg($syncScript)
        . ' ' . escapeshellarg($iniPath)
        . ' ' . escapeshellarg($encodedConfig)
    );

    if (trim($result) === 'changed') {
        writeln('<info>PHP config updated in ' . $iniPath . '</info>');
    } else {
        writeln('<info>PHP config already matches - skipping update</info>');
    }
});

/**
 * Checks for an existing SSH key on the remote server.
 * If none is found, generates a new RSA key and outputs the public key
 * to be added as a deploy key on GitHub.
 */
task('sitehost:ssh', function () {
    if (test('[ ! -f ~/.ssh/id_rsa ]')) {
        writeln('Generating new ssh key');
        run('ssh-keygen -f ~/.ssh/id_rsa -t rsa -N ""');
        run('cat ~/.ssh/id_rsa.pub', ['real_time_output' => true]);
        writeln('Copy this key to the projects deploy keys on github');
    } else {
        writeln('ssh key found - skipping');
        run('cat ~/.ssh/id_rsa.pub', ['real_time_output' => true]);
        writeln('Copy this key to the projects deploy keys on github');
    }
});

/**
 * Sitehost
 */
task('sitehost:phpconfig', function () {
    //Update php config to default
    if (test('[ ! -f ~/container/config/php/conf.d/ps-custom.ini ]')) {
        writeln('No default custom php has been configured');
        writeln('Creating "~/container/config/php/conf.d/ps-custom.ini" and adding defaults');
        run('echo "memory_limit=512M" >> ~/container/config/php/conf.d/ps-custom.ini');
        //TODO: POST_MAX
        //TODO: EXECUTION TIME
        //TODO: UPLOAD_MAX
    } else {
        writeln('php has been configured - skipping');
    }
});

task('sitehost:restart', function () {

    //check restart mode
    if (get('sitehost_restart_mode') == 'restart-apache-php') {
        writeln('<info>Restarting apache & php</info>');
        run('supervisorctl restart apache2 php');
        return;
    }

    if (get('sitehost_restart_mode') == 'signal-apache-php') {
        writeln('<info>signal SIGUSR2 php</info>');
        run('supervisorctl signal SIGUSR2 php');
        writeln('<info>signal SIGUSR1 apache2</info>');
        run('supervisorctl signal SIGUSR1 apache2');
        return;
    }

    //fallback to normal

    if (testLocally('[ -f /var/www/sitehost-api-key.txt ]')) {
        $config = file_get_contents('/var/www/sitehost-api-key.txt');
        set('sitehost_api_key', trim($config));
    }

    if (!get('sitehost_api_key')) {
        writeln('<error>SKIPPING SITEHOST RESTART - sitehost_api_key not set - You may need to add a the sitehost-api-key.txt to your parent directory or update your docker image</error>');
        return;
    }

    if (!get('sitehost_client_id')) {
        writeln('<error>SKIPPING SITEHOST RESTART - sitehost_client_id not set</error>');
        return;
    }

    if (!get('sitehost_server_name')) {
        writeln('<error>SKIPPING SITEHOST RESTART - sitehost_server_name not set</error>');
        return;
    }

    if (!get('sitehost_stack_name')) {
        writeln('<error>SKIPPING SITEHOST RESTART - sitehost_stack_name not set</error>');
        return;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, "https://api.sitehost.nz/1.2/cloud/stack/restart.json");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_POST, 1);
    $body = array(
        'apikey' => get('sitehost_api_key'),
        'client_id' => get('sitehost_client_id'),
        'server' => get('sitehost_server_name'),
        'name' => get('sitehost_stack_name'),
    );
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    writeln('<info>Trigger a containter restart {{sitehost_stack_name}} on {{sitehost_server_name}}</info>');

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    writeln('<info>Response from Sitehost: ' . $response . '</info>');

    curl_close($ch);

    //Todo loop over and wait for success response
});



task('sitehost:backup', function () {
    if (testLocally('[ -f /var/www/sitehost-api-key.txt ]')) {
        $config = file_get_contents('/var/www/sitehost-api-key.txt');
        set('sitehost_api_key', trim($config));
    }

    if (!get('sitehost_api_key')) {
        writeln('<error>SKIPPING SITEHOST BACKUP - sitehost_api_key not set - You may need to add a the sitehost-api-key.txt to your parent directory or update your docker image</error>');
        return;
    }

    if (!get('sitehost_client_id')) {
        writeln('<error>SKIPPING SITEHOST BACKUP - sitehost_client_id not set</error>');
        return;
    }

    if (!get('sitehost_server_name')) {
        writeln('<error>SKIPPING SITEHOST BACKUP - sitehost_server_name not set</error>');
        return;
    }

    if (!get('sitehost_stack_name')) {
        writeln('<error>SKIPPING SITEHOST BACKUP - sitehost_stack_name not set</error>');
        return;
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, "https://api.sitehost.nz/1.2/cloud/stack/backup.json");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_POST, 1);
    $body = array(
        'apikey' => get('sitehost_api_key'),
        'client_id' => get('sitehost_client_id'),
        'server' => get('sitehost_server_name'),
        'name' => get('sitehost_stack_name'),
    );
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    writeln('<info>Trigger a containter backup {{sitehost_stack_name}} on {{sitehost_server_name}}</info>');

    $backupResponse = curl_exec($ch);
    $backupStatusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    writeln('<info>Response from Sitehost: ' . $backupResponse . '</info>');

    curl_close($ch);

    $backupResponse = json_decode($backupResponse, true);

    // if response.status is true, start looping the job endpoint to wait for a completed response
    if ($backupStatusCode == 200 && isset($backupResponse['return']) && isset($backupResponse['return']['job_id'])) {

        writeln('<info>Waiting for backup to complete...</info>');

        $job_url = "https://api.sitehost.nz/1.2/job/get.json?apikey=" . get('sitehost_api_key') . "&job_id=" . $backupResponse['return']['job_id'] . "&type=scheduler"; // scheduler or daemon

        $ch = curl_init();

        // Loop until the job is completed
        do {
            sleep(5); //. Check every 5 seconds for completed backup

            curl_setopt($ch, CURLOPT_URL, $job_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            $jobResponse = curl_exec($ch);
            $jobStatusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            // Decode the response and check the status
            $jobStatus = json_decode($jobResponse, true);

        } while ($jobStatus['return']['state'] != 'Completed');

        curl_close($ch);

        writeln('<info>Backup completed</info>');

    }
});



task('sitehost:deploymentbackup', function () {

    if (askConfirmation('Do you want to run a backup before deploying?')) {
        invoke("sitehost:backup");
    } else {
        writeln('Ok, skipping backup.');
    }

})->select('stage=prod');

/**
 * Download available SiteHost application and Apache logs for either CMS.
 */
task('savefromremote:logs', function () {
    runLocally('mkdir -p ./from-remote/logs/apache2');

    foreach (['silverstripe.log', 'apache2/error.log', 'apache2/access.log'] as $log) {
        $remotePath = '/container/logs/' . $log;
        if (!test('[ -f ' . escapeshellarg($remotePath) . ' ]')) {
            writeln('<comment>Skipping missing log: ' . $log . '</comment>');
            continue;
        }

        $directory = './from-remote/logs/' . (dirname($log) === '.' ? '' : dirname($log) . '/');
        runLocally('mkdir -p ' . escapeshellarg($directory));
        writeln('<info>Downloading ' . $log . '</info>');
        runLocally(
            'rsync -avzP {{remote_user}}@{{alias}}:' . escapeshellarg($remotePath)
            . ' ' . escapeshellarg($directory),
            ['timeout' => 600]
        );
    }
});

/**
 * Resolve an existing latest-backup path against the chosen backup folder.
 */
function remoteBackupPath($path)
{
    $latest = rtrim(get('remote_backups_path'), '/') . '/latest';
    if ($path === $latest || str_starts_with($path, $latest . '/')) {
        return rtrim(get('remote_backups_path'), '/') . '/' . get('remote_backup_name')
            . substr($path, strlen($latest));
    }

    return $path;
}

task('savefromremote:select-backup', function () {
    $script = <<<'PHP_SCRIPT'
$root = $argv[1];
$entries = scandir($root);
if ($entries === false) {
    throw new RuntimeException('Unable to list backup folders: ' . $root);
}
$folders = array_values(array_filter($entries, function ($name) use ($root) {
    return $name !== '.' && $name !== '..' && is_dir($root . '/' . $name);
}));
echo json_encode($folders, JSON_THROW_ON_ERROR);
PHP_SCRIPT;

    $folders = json_decode(run(
        'php -r ' . escapeshellarg($script) . ' ' . escapeshellarg(get('remote_backups_path'))
    ), true, 512, JSON_THROW_ON_ERROR);

    if (empty($folders)) {
        throw new \RuntimeException('No backup folders found in ' . get('remote_backups_path'));
    }

    rsort($folders, SORT_NATURAL);
    $choices = array_combine($folders, $folders);
    $default = isset($choices['latest']) ? 'latest' : array_key_first($choices);
    $choice = askChoice('Choose a backup folder to download', $choices, $default);
    // Deployer returns an array when running with quiet output.
    if (is_array($choice)) {
        $choice = reset($choice);
    }
    if (!in_array($choice, $folders, true)) {
        throw new \InvalidArgumentException('Invalid backup folder selected.');
    }

    set('remote_backup_name', $choice);
    writeln('<info>Using backup: ' . $choice . '</info>');
});

task('savefromremote:use-latest', function () {
    set('remote_backup_name', 'latest');
});
