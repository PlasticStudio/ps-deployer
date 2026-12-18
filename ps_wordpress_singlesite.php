<?php

namespace Deployer;

use Deployer\Exception\GracefulShutdownException;

// Loaded by ps_wordpress.php; single-site mode is selected when each task runs.
task('wordpress:singlesite:syncfromremote:db', function () {
    $remoteUser  = get('remote_user');
    $hostname    = get('hostname');
    $sharedPath  = get('shared_path');
    $localUrl    = 'http://' . get('local_url');
    $localWpPath = get('local_wp_path');
    $localWp     = get('local_wp_binary');

    writeln('<comment>Detecting remote URL...</comment>');
    $remoteUrl = trim(run("cd {$sharedPath} && ~/bin/wp option get siteurl --allow-root"));
    writeln("<info>Remote URL: {$remoteUrl}</info>");
    writeln("<info>Local URL: {$localUrl}</info>");
    writeln("<info>Local WP Path: {$localWpPath}</info>");

    $skipTablesOption = buildSkipTablesOption();
    $skippedOptionsBackup = preserveWordPressOptions();

    writeln('<comment>Exporting remote database and importing locally...</comment>');
    $exportCommand = "ssh {$remoteUser}@{$hostname} \"cd {$sharedPath} && ~/bin/wp db export - --allow-root {$skipTablesOption}\"";
    runLocally(
        $exportCommand . " | {$localWp} db import - --path={$localWpPath}",
        ['timeout' => 1800]
    );
    writeln('<info>Database imported</info>');

    writeln('<comment>Running search-replace: ' . $remoteUrl . ' → ' . $localUrl . '...</comment>');
    runLocally(
        "{$localWp} search-replace '{$remoteUrl}' '{$localUrl}' --all-tables --precise --skip-columns=guid --path={$localWpPath}",
        ['timeout' => 1800]
    );
    writeln('<info>Search-replace complete</info>');

    restoreWordPressOptions($skippedOptionsBackup);

    writeln('<comment>Flushing cache...</comment>');
    runLocally("{$localWp} cache flush --path={$localWpPath}");

    writeln('<comment>Flushing rewrite rules...</comment>');
    runLocally("{$localWp} rewrite flush --hard --path={$localWpPath}");

    // If template parts are missing images/buttons, the wp_theme term may be mismatched.
    // Run manually: /usr/local/bin/wp post list --post_type=wp_template_part --format=ids --path=/var/www/html | xargs -I {} /usr/local/bin/wp post term set {} wp_theme electra --path=/var/www/html

    writeln('<info>Database sync complete</info>');
});

task('wordpress:singlesite:synctoremote:confirm', function () {
    $siteUrl = get('site_url');
    $input = ask("You are about to OVERWRITE the REMOTE database, plugins and uploads on {$siteUrl}. Type the site URL to confirm: ");

    if (trim($input) !== $siteUrl) {
        writeln('<error>Input did not match. Aborting.</error>');
        throw new GracefulShutdownException('User aborted the sync.');
    }

    writeln("<info>Confirmed. Taking a backup and syncing to {$siteUrl}...</info>");
});

task('wordpress:singlesite:synctoremote:db', function () {
    $remoteUser = get('remote_user');
    $hostname   = get('hostname');
    $sharedPath = get('shared_path');
    $localUrl   = 'http://' . get('local_url');
    $localWp    = get('local_wp_binary');
    $localWpPath = get('local_wp_path');
    $remoteUrl  = 'https://' . get('site_url');

    writeln("<info>Local URL: {$localUrl}</info>");
    writeln("<info>Remote URL: {$remoteUrl}</info>");

    $skipTablesOption = buildSkipTablesOption();
    $skippedOptionsBackup = preserveWordPressOptions(true);

    writeln('<comment>Exporting local database and importing to remote...</comment>');
    runLocally(
        "{$localWp} db export - --path={$localWpPath} {$skipTablesOption} | ssh {$remoteUser}@{$hostname} \"cd {$sharedPath} && ~/bin/wp db import - --allow-root\"",
        ['timeout' => 1800]
    );

    writeln('<comment>Running search-replace on remote...</comment>');
    run(
        "cd {$sharedPath} && ~/bin/wp search-replace '{$localUrl}' '{$remoteUrl}' --all-tables --precise --skip-columns=guid --allow-root",
        ['timeout' => 1800]
    );

    restoreWordPressOptions($skippedOptionsBackup, true);

    run("cd {$sharedPath} && ~/bin/wp cache flush --allow-root");
    run("cd {$sharedPath} && ~/bin/wp rewrite flush --hard --allow-root");
    writeln('<info>Database sync complete</info>');
});
