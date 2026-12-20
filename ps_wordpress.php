<?php

namespace Deployer;

use Deployer\Exception\GracefulShutdownException;

require __DIR__ . '/ps_base.php';
require __DIR__ . '/ps_ssh.php';

set('keep_releases', 5);
set('writable_mode', 'chmod');
set('remote_db_backup_path', '/container/backups/containers/latest/databases');
set('remote_assets_backup_path', '/container/backups/containers/latest/application/public/wp-content/uploads/');
set('remote_plugins_backup_path', '/container/backups/containers/latest/application/public/wp-content/plugins/');
set('deploy_path', '/container/application/theme');
set('identity_file', '~/.ssh/id_rsa');
set('shared_path', '/container/application/public');
set('sitehost_restart_mode', 'container');
set('sub_directory', 'wp-content/themes');

set('shared_dirs', []);
set('shared_files', []);
set('writable_dirs', []);

set('default_skip_tables', [
    // Formidable Forms — submissions; form and field definitions still sync.
    'wp_frm_items',
    'wp_frm_item_metas',

    // WP Activity Log — activity events and metadata.
    'wp_wsal_occurrences',
    'wp_wsal_metadata',

    // Redirection — redirect and 404 logs; redirect rules still sync.
    'wp_redirection_logs',
    'wp_redirection_404',

    // Action Scheduler — scheduled actions, claims, groups, and logs.
    'wp_actionscheduler_actions',
    'wp_actionscheduler_claims',
    'wp_actionscheduler_groups',
    'wp_actionscheduler_logs',

    // Wordfence — security logs, scan data, caches, and configuration.
    'wp_wfauditevents',
    'wp_wfblockediplog',
    'wp_wfblocks7',
    'wp_wfconfig',
    'wp_wfcrawlers',
    'wp_wffilechanges',
    'wp_wffilemods',
    'wp_wfhits',
    'wp_wfhoover',
    'wp_wfissues',
    'wp_wfknownfilelist',
    'wp_wflivetraffichuman',
    'wp_wflocs',
    'wp_wflogins',
    'wp_wfnotifications',
    'wp_wfpendingissues',
    'wp_wfreversecache',
    'wp_wfsecurityevents',
    'wp_wfsnipcache',
    'wp_wfstatus',
    'wp_wftrafficrates',
    'wp_wfwaffailures',
]);
set('skip_tables', []);

// Exclude Formidable submission uploads, including multisite upload trees.
set('default_upload_excludes', ['formidable/']);
set('upload_excludes', []);

set('local_wp_path', '/var/www/html');
set('local_wp_binary', '/usr/local/bin/wp');

function buildSkipTablesOption($remote = false)
{
    $wp = $remote
        ? 'cd ' . escapeshellarg(get('shared_path')) . ' && ~/bin/wp --allow-root'
        : escapeshellarg(get('local_wp_binary')) . ' --path=' . escapeshellarg(get('local_wp_path'));
    $prefixCommand = $wp . ' config get table_prefix --type=variable';
    $tablesCommand = $wp . ' db tables --all-tables --format=json';
    $prefix = trim($remote ? run($prefixCommand) : runLocally($prefixCommand));
    if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
        throw new \RuntimeException('Invalid source WordPress table prefix.');
    }
    $available = json_decode($remote ? run($tablesCommand) : runLocally($tablesCommand), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($available)) {
        throw new \RuntimeException('Unable to list source WordPress tables.');
    }
    $extra = array_values(array_unique(array_filter(array_map('trim', get('skip_tables')))));
    $tables = [];

    foreach ($available as $table) {
        if (in_array($table, $extra, true)) {
            $tables[] = $table;
            continue;
        }
        foreach (get('default_skip_tables') as $default) {
            // Defaults use wp_ as a placeholder; resolve actual names and casing.
            $pattern = str_starts_with($default, 'wp_')
                ? preg_quote($prefix, '/') . '(?:[0-9]+_)?' . preg_quote(substr($default, 3), '/')
                : preg_quote($default, '/');
            if (preg_match('/^' . $pattern . '$/i', $table)) {
                $tables[] = $table;
                break;
            }
        }
    }

    return empty($tables) ? '' : '--exclude_tables=' . escapeshellarg(implode(',', $tables));
}

function buildWordpressUploadExcludes()
{
    $patterns = array_unique(array_merge(get('default_upload_excludes'), get('upload_excludes')));
    return implode(' ', array_map(function ($pattern) {
        return '--exclude=' . escapeshellarg($pattern);
    }, $patterns));
}

// ==================================================================
// SiteHost

/**
 * Checks if wp-cli is installed on the remote server.
 * If not found, downloads and installs it to ~/bin/wp.
 */
task('sitehost:wpcli', function () {
    if (test('command -v wp')) {
        writeln('<info>wp-cli is already installed: ' . run('wp --info --allow-root 2>&1 | head -1') . '</info>');
    } else {
        writeln('wp-cli not found — installing...');
        run('mkdir -p ~/bin');
        run('curl -sS -o ~/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar');
        run('chmod +x ~/bin/wp');
        run('echo "export PATH=\$HOME/bin:\$PATH" >> ~/.bashrc');
        writeln('<info>wp-cli installed to ~/bin/wp</info>');
        writeln('<comment>Note: You may need to reconnect or run `source ~/.bashrc` for `wp` to be available in PATH.</comment>');
    }
});

/**
 * Modifies wp-config.php on the remote server:
 * - Comments out the WP_DEBUG definition.
 * - Inserts a require_once for wp-config-env.php above the "stop editing" line.
 */
task('sitehost:config', function () {
    $wpConfig = '/container/application/public/wp-config.php';
    $wpConfigEnv = '/container/application/public/wp-config-env.php';

    // Stage 1: Comment out WP_DEBUG
    run("sed -i \"s|^define('WP_DEBUG', false);|// define('WP_DEBUG', false);|\" {$wpConfig}");
    writeln('<info>WP_DEBUG line commented out in ' . $wpConfig . '</info>');

    // Stage 2: Insert require_once above the "stop editing" line (only if not already present)
    run("grep -qF \"require_once(ABSPATH . 'wp-config-env.php');\" {$wpConfig} || sed -i \"/\\/\\* That's all, stop editing! Happy blogging. \\*\\//i require_once(ABSPATH . 'wp-config-env.php');\" {$wpConfig}");
    writeln('<info>require_once wp-config-env.php inserted in ' . $wpConfig . '</info>');

    // Stage 3: Touch wp-config-env.php with <?php at the start (only if not already present)
    run("[ -f {$wpConfigEnv} ] || echo '<?php' > {$wpConfigEnv}");
    writeln('<info>wp-config-env.php created at ' . $wpConfigEnv . '</info>');
});

/**
 * Install PS Dashboard when missing and enable its WordPress-managed updates.
 */
task('wordpress:install-dashboard', function () {
    if (test('command -v wp')) {
        $binary = 'wp';
    } else {
        if (!test('[ -x ~/bin/wp ]')) {
            invoke('sitehost:wpcli');
        }
        $binary = '~/bin/wp';
    }
    $wp = 'cd ' . escapeshellarg(get('shared_path')) . ' && ' . $binary . ' --allow-root --skip-plugins --skip-themes';

    if (!test($wp . ' core is-installed')) {
        throw new \RuntimeException('WordPress must be configured and installed before installing PS Dashboard.');
    }

    if (test($wp . ' plugin is-installed ps-dashboard')) {
        writeln('<info>PS Dashboard is already installed; preserving its files and activation state.</info>');
        return;
    }

    $release = json_decode(run(
        'curl -fsSL --connect-timeout 10 --max-time 30 '
        . '-H ' . escapeshellarg('Accept: application/vnd.github+json') . ' '
        . escapeshellarg('https://api.github.com/repos/PlasticStudio/ps-wordpress-dashboard/releases/latest')
    ), true, 512, JSON_THROW_ON_ERROR);
    $url = null;
    foreach ($release['assets'] ?? [] as $asset) {
        if (preg_match('/^ps-dashboard-\d+\.\d+\.\d+\.zip$/', $asset['name'] ?? '')
            && strpos($asset['browser_download_url'] ?? '', 'https://github.com/PlasticStudio/ps-wordpress-dashboard/releases/download/') === 0) {
            $url = $asset['browser_download_url'] ?? null;
            break;
        }
    }
    if (!$url) {
        throw new \RuntimeException('The latest PS Dashboard release has no packaged plugin ZIP.');
    }

    $activate = test($wp . ' core is-installed --network') ? '--activate-network' : '--activate';
    run($wp . ' plugin install ' . escapeshellarg($url) . ' ' . $activate, ['timeout' => 300]);

    run($wp . ' plugin auto-updates enable ps-dashboard');
});

/**
 * Prepare WP-CLI, SSH, wp-config.php, PHP settings, and PS Dashboard.
 */
task('sitehost:prepare', [
    'sitehost:wpcli',
    'sitehost:ssh',
    'sitehost:config',
    'sitehost:sync-config',
    'wordpress:install-dashboard',
]);

// ==================================================================
// Ongoing Development

task('savefromremote', [
    'savefromremote:select-backup',
    'savefromremote:db',
    'savefromremote:plugins',
    'savefromremote:assets'
]);

task('savefromremote:latest', [
    'sitehost:backup',
    'savefromremote:use-latest',
    'savefromremote:db',
    'savefromremote:plugins',
    'savefromremote:assets'
]);

task('syncfromremote', [
    'syncfromremote:confirm',
    'syncfromremote:db',
    'syncfromremote:plugins',
    'syncfromremote:themes',
    'syncfromremote:assets'
]);

task('syncfromremote:confirm', function () {
    $themeFolder = get('theme_folder');

    if (!askConfirmation("This will OVERWRITE your LOCAL database, plugins, themes except {$themeFolder}, and uploads. Continue?")) {
        writeln('Aborting sync.');
        throw new GracefulShutdownException('User aborted the sync.');
    }
});

task('savefromremote:db', function () {
    $path = remoteBackupPath(get('remote_db_backup_path'));
    writeln('<info>Retrieving database backup from ' . $path . '</info>');
    runLocally(
        'rsync -aqzrP {{remote_user}}@{{alias}}:' . escapeshellarg($path) . ' ./from-remote/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

task('syncfromremote:db', function () {
    $mode = is_array(get('local_url', null)) ? 'multisite' : 'singlesite';
    invoke("wordpress:{$mode}:syncfromremote:db");
});

task('savefromremote:assets', function () {
    $path = remoteBackupPath(get('remote_assets_backup_path'));
    writeln('<info>Downloading uploads from ' . $path . '</info>');
    runLocally(
        'rsync -avhzrP ' . buildWordpressUploadExcludes()
        . ' {{remote_user}}@{{alias}}:' . escapeshellarg(rtrim($path, '/') . '/')
        . ' ./from-remote/uploads/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

task('syncfromremote:assets', function () {
    writeln('<info>Syncing uploads from SiteHost, excluding form submissions</info>');
    runLocally('mkdir -p ./wp-content/uploads');
    // Rsync preserves excluded folders while deleting other stale local uploads.
    runLocally(
        'rsync -avhzrP --delete ' . buildWordpressUploadExcludes()
        . ' {{remote_user}}@{{alias}}:{{shared_path}}/wp-content/uploads/ ./wp-content/uploads/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

task('savefromremote:plugins', function () {
    $path = remoteBackupPath(get('remote_plugins_backup_path'));
    writeln('<info>Downloading plugins from ' . $path . '</info>');
    runLocally(
        'rsync -avhzrP {{remote_user}}@{{alias}}:' . escapeshellarg(rtrim($path, '/') . '/')
        . ' ./from-remote/plugins/',
        ['timeout' => 1800]
    );
    writeln('<info>Done!</info>');
});

task('syncfromremote:plugins', function () {
    writeln('<info>Save plugins from SiteHost</info>');
    writeln('<comment>Note: These replace your local wp-content/plugins directory</comment>');
    writeln('<comment>Running rsync command rsync -avhzrP {{remote_user}}@{{alias}}:{{shared_path}}/wp-content/plugins/ ./wp-content/plugins/</comment>');
    // Clear existing plugins before syncing to avoid deleted plugins lingering in the plugins directory
    runLocally('rm -rf ./wp-content/plugins/*');
    //-a, –archive | -v, –verbose | -h, –human-readable | -z, –compress | r, –recursive | -P,  --partial and --progress
    runLocally('rsync -avhzrP {{remote_user}}@{{alias}}:{{shared_path}}/wp-content/plugins/ ./wp-content/plugins/', ['timeout' => 1800]);
    writeln('<info>Done!</info>');
});

task('syncfromremote:themes', function () {
    $themeFolder = trim(get('theme_folder'));

    if ($themeFolder === '') {
        throw new GracefulShutdownException('theme_folder must be set before syncing themes from remote.');
    }

    $themeExclude = escapeshellarg('/' . trim($themeFolder, '/'));

    writeln('<info>Save themes from SiteHost</info>');
    writeln("<comment>Note: These replace your local wp-content/themes directory except {$themeFolder}</comment>");
    writeln("<comment>Running rsync command rsync -avhzrP --delete --exclude={$themeExclude} {{remote_user}}@{{alias}}:{{shared_path}}/wp-content/themes/ ./wp-content/themes/</comment>");
    runLocally('mkdir -p ./wp-content/themes');
    // Exclude by name, not directory path, because deployed themes may be symlinked on the remote.
    runLocally("rsync -avhzrP --delete --exclude={$themeExclude} {{remote_user}}@{{alias}}:{{shared_path}}/wp-content/themes/ ./wp-content/themes/", ['timeout' => 1800]);
    writeln('<info>Done!</info>');
});

task('synctoremote', [
    'synctoremote:confirm',
    'synctoremote:doubleconfirm',
    'sitehost:backup',
    'synctoremote:plugins',
    'synctoremote:assets',
    'synctoremote:db',
]);

task('synctoremote:confirm', function () {
    $mode = is_array(get('local_url', null)) ? 'multisite' : 'singlesite';
    invoke("wordpress:{$mode}:synctoremote:confirm");
});

task('synctoremote:doubleconfirm', function () {
    if (!askConfirmation('WARNING: Are you sure you want to sync your local environment to production?')) {
        writeln('Ok, quitting.');
        throw new GracefulShutdownException('User aborted the sync.');
    }
})->select('stage=prod');

task('synctoremote:plugins', function () {
    $remoteUser = get('remote_user');
    $hostname   = get('hostname');
    $sharedPath = get('shared_path');

    writeln('<info>Syncing plugins to remote...</info>');
    writeln('<comment>Note: This replaces the remote wp-content/plugins directory</comment>');

    run("rm -rf {$sharedPath}/wp-content/plugins/*");
    runLocally(
        "rsync -avhzrP ./wp-content/plugins/ {$remoteUser}@{$hostname}:{$sharedPath}/wp-content/plugins/",
        ['timeout' => 1800]
    );

    writeln('<info>Done!</info>');
});

task('synctoremote:assets', function () {
    $remoteUser = get('remote_user');
    $hostname   = get('hostname');
    $sharedPath = get('shared_path');

    writeln('<info>Syncing uploads to remote...</info>');
    writeln('<comment>Excluded form submission uploads on the remote are preserved</comment>');

    runLocally(
        'rsync -avhzrP --delete ' . buildWordpressUploadExcludes()
        . " ./wp-content/uploads/ {$remoteUser}@{$hostname}:{$sharedPath}/wp-content/uploads/",
        ['timeout' => 1800]
    );

    writeln('<info>Done!</info>');
});

task('synctoremote:db', function () {
    $mode = is_array(get('local_url', null)) ? 'multisite' : 'singlesite';
    invoke("wordpress:{$mode}:synctoremote:db");
});

// ==================================================================
// Deployment

/**
 * Prompts for confirmation before deploying to production.
 * Aborts the deployment if the user does not confirm.
 */
task('confirm', function () {
    if (!askConfirmation('Are you sure you want to deploy to production?')) {
        writeln('Ok, quitting.');
        throw new GracefulShutdownException('User aborted the deployment.');
    }
})->select('stage=prod');

/**
 * Uploads wp-config-env.php from the local project root to the remote server.
 * Aborts deployment if the file is not present locally.
 */
task('deploy:config', function () {
    // Find project root (3 levels up from this file)
    $localFile = dirname(__DIR__, 3) . '/wp-config-env.php';
    if (!file_exists($localFile)) {
        throw new GracefulShutdownException('wp-config-env.php not found locally. Deployment aborted.');
    }

    $remoteUser = get('remote_user');
    $alias = get('alias');
    $remotePath = '/container/application/public/';
    writeln("<comment>Running rsync command: rsync -avP $localFile $remoteUser@$alias:$remotePath</comment>");
    runLocally("rsync -avP $localFile $remoteUser@$alias:$remotePath", ['timeout' => 60]);
    writeln('<info>wp-config-env.php uploaded to /container/application/public/</info>');
});

/**
 * Runs composer install in the theme directory if composer.json is present.
 */
task('composer:install', function () {
    $themePath = '{{release_path}}/{{theme_folder}}';
    $lsOutput = run('ls -lah ' . $themePath . ' || echo "[theme directory missing]"');
    writeln($lsOutput);
    // $realPath = run('cd ' . $themePath . ' && pwd || echo "[theme directory missing]"');
    $composerExists = test('[ -f ' . $themePath . '/composer.json ]');
    if ($composerExists) {
        run('cd ' . $themePath . ' && composer install --no-dev --optimize-autoloader');
        writeln('<info>Composer install complete in theme directory</info>');
    } else {
        writeln('<comment>No composer.json found in theme directory — skipping composer install for theme</comment>');
    }
});

/**
 * Creates a symlink from the shared WordPress theme directory to the current
 * Deployer release. Moves aside any existing non-symlinked theme directory.
 */
task('wordpress:theme:symlink', function () {
    $wpThemeDir = '{{shared_path}}/{{sub_directory}}/{{theme_folder}}';
    $deployerCurrent = '{{deploy_path}}/current/{{theme_folder}}';

    run('mkdir -p ' . dirname($wpThemeDir));

    if (test('[ ! -L ' . $wpThemeDir . ' ] && [ -d ' . $wpThemeDir . ' ]')) {
        writeln('<comment>Theme directory exists as real dir — moving aside to {{theme_folder}}-backup</comment>');
        run('mv ' . $wpThemeDir . ' ' . $wpThemeDir . '-backup');
    }

    run('ln -sfn ' . $deployerCurrent . ' ' . $wpThemeDir);
    writeln('<info>Symlinked: ' . $wpThemeDir . ' → ' . $deployerCurrent . '</info>');
});

desc('Deploy theme');
task('deploy', [
    'confirm',
    'sitehost:deploymentbackup',
    'deploy:config',
    'deploy:prepare',
    'deploy:publish',
    'wordpress:theme:symlink',
    'composer:install',
    'sitehost:sync-config',
    'wordpress:install-dashboard',
]);

after('deploy:failed', 'deploy:unlock');

require __DIR__ . '/ps_wordpress_singlesite.php';
require __DIR__ . '/ps_wordpress_multisite.php';
