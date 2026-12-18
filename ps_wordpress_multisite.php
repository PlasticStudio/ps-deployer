<?php

namespace Deployer;

// Loaded by ps_wordpress.php; multisite is selected when each task runs.
task('wordpress:multisite:syncfromremote:db', function () {
    writeln('<info>NOTICE: Running database sync in multisite mode.</info>');

    $remoteUser  = get('remote_user');
    $hostname    = get('hostname');
    $sharedPath  = get('shared_path');
    $localWpPath = get('local_wp_path');
    $localWp     = get('local_wp_binary');
    $remoteUrls  = get('site_url');
    $localUrls   = get('local_url');

    if (!is_array($remoteUrls) || !is_array($localUrls)) {
        throw new \RuntimeException(
            'Multisite sync requires site_url and local_url to be arrays, with the primary site first.'
        );
    }

    if (count($remoteUrls) !== count($localUrls) || count($remoteUrls) === 0) {
        throw new \RuntimeException(
            'Multisite sync requires site_url and local_url to contain the same non-zero number of entries.'
        );
    }

    $sites = [];
    foreach (array_combine($remoteUrls, $localUrls) as $remoteUrl => $localUrl) {
        $remoteUrl = str_contains($remoteUrl, '://') ? rtrim($remoteUrl, '/') : 'https://' . rtrim($remoteUrl, '/');
        $localUrl = str_contains($localUrl, '://') ? rtrim($localUrl, '/') : 'http://' . rtrim($localUrl, '/');
        $remoteDomain = parse_url($remoteUrl, PHP_URL_HOST);
        $localDomain = parse_url($localUrl, PHP_URL_HOST);

        if (!$remoteDomain || !$localDomain) {
            throw new \RuntimeException("Invalid multisite URL mapping: {$remoteUrl} -> {$localUrl}");
        }

        $sites[] = compact('remoteUrl', 'localUrl', 'remoteDomain', 'localDomain');
    }

    writeln('<comment>Multisite URL mappings:</comment>');
    foreach ($sites as $site) {
        writeln("<info>{$site['remoteUrl']} -> {$site['localUrl']}</info>");
    }

    $skippedOptionsBackup = preserveWordPressOptions();

    writeln('<comment>Exporting remote database and importing locally...</comment>');
    runLocally(
        'bash -o pipefail -c ' . escapeshellarg(sprintf(
            'ssh %s@%s %s | %s db import - --path=%s',
            escapeshellarg($remoteUser),
            escapeshellarg($hostname),
            escapeshellarg(sprintf(
                'cd %s && ~/bin/wp db export - --allow-root %s',
                escapeshellarg($sharedPath),
                buildSkipTablesOption()
            )),
            escapeshellarg($localWp),
            escapeshellarg($localWpPath)
        )),
        ['timeout' => 1800]
    );
    writeln('<info>Database imported</info>');

    $tablePrefix = trim(runLocally(sprintf(
        '%s config get table_prefix --type=variable --path=%s',
        escapeshellarg($localWp),
        escapeshellarg($localWpPath)
    )));

    if (!preg_match('/^[A-Za-z0-9_]+$/', $tablePrefix)) {
        throw new \RuntimeException("Invalid WordPress database prefix: {$tablePrefix}");
    }

    $case = '';
    $remoteDomains = [];
    foreach ($sites as $site) {
        $remoteDomain = str_replace("'", "''", $site['remoteDomain']);
        $localDomain = str_replace("'", "''", $site['localDomain']);
        $case .= " WHEN '{$remoteDomain}' THEN '{$localDomain}'";
        $remoteDomains[] = "'{$remoteDomain}'";
    }

    $domainList = implode(', ', $remoteDomains);
    $sql = "UPDATE {$tablePrefix}site SET domain = CASE domain{$case} ELSE domain END WHERE domain IN ({$domainList}); "
        . "UPDATE {$tablePrefix}blogs SET domain = CASE domain{$case} ELSE domain END WHERE domain IN ({$domainList});";

    writeln('<comment>Updating multisite network and site domains...</comment>');
    runLocally(sprintf(
        '%s db query %s --path=%s',
        escapeshellarg($localWp),
        escapeshellarg($sql),
        escapeshellarg($localWpPath)
    ));

    foreach ($sites as $site) {
        writeln("<comment>Running search-replace: {$site['remoteUrl']} -> {$site['localUrl']}...</comment>");
        runLocally(sprintf(
            '%s search-replace %s %s --network --all-tables --precise --skip-columns=guid --path=%s',
            escapeshellarg($localWp),
            escapeshellarg($site['remoteUrl']),
            escapeshellarg($site['localUrl']),
            escapeshellarg($localWpPath)
        ), ['timeout' => 1800]);
    }

    restoreWordPressOptions($skippedOptionsBackup);

    writeln('<comment>Flushing cache and rewrite rules...</comment>');
    runLocally(sprintf('%s cache flush --path=%s', escapeshellarg($localWp), escapeshellarg($localWpPath)));
    runLocally(sprintf('%s rewrite flush --hard --path=%s', escapeshellarg($localWp), escapeshellarg($localWpPath)));

    writeln('<comment>Synced sites:</comment>');
    runLocally(sprintf(
        '%s site list --fields=blog_id,url --path=%s',
        escapeshellarg($localWp),
        escapeshellarg($localWpPath)
    ), ['real_time_output' => true]);

    writeln('<info>Multisite database sync complete</info>');
});

task('wordpress:multisite:synctoremote:confirm', function () {
    $remoteUrls = get('site_url');

    if (!is_array($remoteUrls) || count($remoteUrls) === 0) {
        throw new \RuntimeException(
            'Multisite sync requires site_url to be a non-empty array, with the primary site first.'
        );
    }

    $siteUrl = $remoteUrls[0];
    $input = ask("You are about to OVERWRITE the REMOTE database, plugins and uploads on {$siteUrl}. Type the site URL to confirm: ");

    if (trim($input) !== $siteUrl) {
        writeln('<error>Input did not match. Aborting.</error>');
        throw new \Deployer\Exception\GracefulShutdownException('User aborted the sync.');
    }

    writeln("<info>Confirmed. Taking a backup and syncing to {$siteUrl}...</info>");
});

task('wordpress:multisite:synctoremote:db', function () {
    writeln('<info>NOTICE: Running database sync in multisite mode.</info>');

    $sharedPath  = get('shared_path');
    $localWpPath = get('local_wp_path');
    $localWp     = get('local_wp_binary');
    $localUrls   = get('local_url');
    $remoteUrls  = get('site_url');

    if (!is_array($localUrls) || !is_array($remoteUrls)) {
        throw new \RuntimeException(
            'Multisite sync requires local_url and site_url to be arrays, with the primary site first.'
        );
    }

    if (count($localUrls) !== count($remoteUrls) || count($localUrls) === 0) {
        throw new \RuntimeException(
            'Multisite sync requires local_url and site_url to contain the same non-zero number of entries.'
        );
    }

    $sites = [];
    foreach (array_combine($localUrls, $remoteUrls) as $localUrl => $remoteUrl) {
        $localUrl = str_contains($localUrl, '://') ? rtrim($localUrl, '/') : 'http://' . rtrim($localUrl, '/');
        $remoteUrl = str_contains($remoteUrl, '://') ? rtrim($remoteUrl, '/') : 'https://' . rtrim($remoteUrl, '/');
        $localDomain = parse_url($localUrl, PHP_URL_HOST);
        $remoteDomain = parse_url($remoteUrl, PHP_URL_HOST);

        if (!$localDomain || !$remoteDomain) {
            throw new \RuntimeException("Invalid multisite URL mapping: {$localUrl} -> {$remoteUrl}");
        }

        $sites[] = compact('localUrl', 'remoteUrl', 'localDomain', 'remoteDomain');
    }

    writeln('<comment>Multisite URL mappings:</comment>');
    foreach ($sites as $site) {
        writeln("<info>{$site['localUrl']} -> {$site['remoteUrl']}</info>");
    }

    $skippedOptionsBackup = preserveWordPressOptions(true);

    writeln('<comment>Exporting local database and importing to remote...</comment>');
    runLocally(
        'bash -o pipefail -c ' . escapeshellarg(sprintf(
            '%s db export - --path=%s %s | ssh %s@%s %s',
            escapeshellarg($localWp),
            escapeshellarg($localWpPath),
            buildSkipTablesOption(),
            escapeshellarg(get('remote_user')),
            escapeshellarg(get('hostname')),
            escapeshellarg(
                sprintf(
                    'cd %s && ~/bin/wp db import - --allow-root',
                    escapeshellarg($sharedPath)
                )
            )
        )),
        ['timeout' => 1800]
    );
    writeln('<info>Database imported</info>');

    $tablePrefix = trim(run(sprintf(
        'cd %s && ~/bin/wp config get table_prefix --type=variable --allow-root',
        escapeshellarg($sharedPath)
    )));

    if (!preg_match('/^[A-Za-z0-9_]+$/', $tablePrefix)) {
        throw new \RuntimeException("Invalid WordPress database prefix: {$tablePrefix}");
    }

    // Repair the network tables before loading WordPress. Until these domains
    // match DOMAIN_CURRENT_SITE, normal WP-CLI commands redirect to wp-signup.php.
    $case = '';
    $localDomains = [];
    foreach ($sites as $site) {
        $localDomain = str_replace("'", "''", $site['localDomain']);
        $remoteDomain = str_replace("'", "''", $site['remoteDomain']);
        $case .= " WHEN '{$localDomain}' THEN '{$remoteDomain}'";
        $localDomains[] = "'{$localDomain}'";
    }

    $domainList = implode(', ', $localDomains);
    $sql = "UPDATE {$tablePrefix}site SET domain = CASE domain{$case} ELSE domain END WHERE domain IN ({$domainList}); "
        . "UPDATE {$tablePrefix}blogs SET domain = CASE domain{$case} ELSE domain END WHERE domain IN ({$domainList});";

    writeln('<comment>Updating remote multisite network and site domains...</comment>');
    run(sprintf(
        'cd %s && ~/bin/wp db query %s --allow-root',
        escapeshellarg($sharedPath),
        escapeshellarg($sql)
    ));

    foreach ($sites as $site) {
        writeln("<comment>Running remote search-replace: {$site['localUrl']} -> {$site['remoteUrl']}...</comment>");
        run(sprintf(
            'cd %s && ~/bin/wp search-replace %s %s --network --all-tables --precise --skip-columns=guid --allow-root',
            escapeshellarg($sharedPath),
            escapeshellarg($site['localUrl']),
            escapeshellarg($site['remoteUrl'])
        ), ['timeout' => 1800]);
    }

    restoreWordPressOptions($skippedOptionsBackup, true);

    writeln('<comment>Flushing remote cache and rewrite rules...</comment>');
    run(sprintf('cd %s && ~/bin/wp cache flush --allow-root', escapeshellarg($sharedPath)));
    run(sprintf('cd %s && ~/bin/wp rewrite flush --hard --allow-root', escapeshellarg($sharedPath)));

    writeln('<comment>Synced remote sites:</comment>');
    run(sprintf(
        'cd %s && ~/bin/wp site list --fields=blog_id,url --allow-root',
        escapeshellarg($sharedPath)
    ), ['real_time_output' => true]);

    writeln('<info>Multisite database sync complete</info>');
});

desc('Change a remote multisite domain after checking config and backing up the database');
task('changemultisitedomain', function () {
    if (!is_array(get('local_url', null))) {
        throw new \RuntimeException('changemultisitedomain requires local_url to be an array of multisite domains.');
    }

    writeln('<info>NOTICE: Running domain change in multisite mode.</info>');

    if (count(selectedHosts()) !== 1) {
        throw new \RuntimeException(
            'Select exactly one target host, for example: stage=uat or stage=prod.'
        );
    }

    $environment = get('labels')['stage'] ?? get('hostname');
    writeln("<info>Target environment: {$environment}</info>");

    $sharedPath = get('shared_path');
    $fromDomain = strtolower(trim((string) ask('Current multisite domain (without scheme or path):')));
    $toDomain   = strtolower(trim((string) ask('New multisite domain (without scheme or path):')));

    foreach ([$fromDomain, $toDomain] as $domain) {
        if (
            !$domain
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_contains($domain, '://')
        ) {
            throw new \RuntimeException(
                'Both domains must be valid hostnames without a scheme or path.'
            );
        }
    }

    if ($fromDomain === $toDomain) {
        throw new \RuntimeException('The source and destination domains must be different.');
    }

    $configuredDomain = trim(run(sprintf(
        'cd %s && ~/bin/wp config get DOMAIN_CURRENT_SITE --type=constant --allow-root',
        escapeshellarg($sharedPath)
    )));

    if ($configuredDomain !== $toDomain) {
        throw new \RuntimeException(
            "DOMAIN_CURRENT_SITE must be {$toDomain} before changing the database; found {$configuredDomain}."
        );
    }

    $input = ask(
        "This will replace {$fromDomain} with {$toDomain} in the {$environment} multisite database. Type {$toDomain} to confirm: "
    );

    if (trim($input) !== $toDomain) {
        writeln('<error>Input did not match. Aborting.</error>');
        throw new \Deployer\Exception\GracefulShutdownException('User aborted the domain change.');
    }

    $backupPath = sprintf(
        '/container/application/backups/pre-domain-change-%s.sql',
        date('Ymd-His')
    );

    writeln("<comment>Backing up the remote database to {$backupPath}...</comment>");
    run(sprintf(
        'cd %s && ~/bin/wp db export %s --allow-root',
        escapeshellarg($sharedPath),
        escapeshellarg($backupPath)
    ), ['timeout' => 1800]);

    $tablePrefix = trim(run(sprintf(
        'cd %s && ~/bin/wp config get table_prefix --type=variable --allow-root',
        escapeshellarg($sharedPath)
    )));

    if (!preg_match('/^[A-Za-z0-9_]+$/', $tablePrefix)) {
        throw new \RuntimeException("Invalid WordPress database prefix: {$tablePrefix}");
    }

    $sqlFromDomain = str_replace("'", "''", $fromDomain);
    $sqlWwwFromDomain = str_replace("'", "''", 'www.' . $fromDomain);
    $sqlToDomain = str_replace("'", "''", $toDomain);
    $sql = "UPDATE {$tablePrefix}site SET domain = '{$sqlToDomain}' "
        . "WHERE domain IN ('{$sqlFromDomain}', '{$sqlWwwFromDomain}'); "
        . "UPDATE {$tablePrefix}blogs SET domain = '{$sqlToDomain}' "
        . "WHERE domain IN ('{$sqlFromDomain}', '{$sqlWwwFromDomain}');";

    writeln('<comment>Updating multisite network and site domains...</comment>');
    run(sprintf(
        'cd %s && ~/bin/wp db query %s --allow-root',
        escapeshellarg($sharedPath),
        escapeshellarg($sql)
    ));

    // Replace URL forms only. Bare-domain replacements could alter email addresses.
    $replacements = [
        ["https://www.{$fromDomain}", "https://{$toDomain}"],
        ["http://www.{$fromDomain}", "http://{$toDomain}"],
        ["//www.{$fromDomain}", "//{$toDomain}"],
        ["https://{$fromDomain}", "https://{$toDomain}"],
        ["http://{$fromDomain}", "http://{$toDomain}"],
        ["//{$fromDomain}", "//{$toDomain}"],
    ];

    foreach ($replacements as [$fromUrl, $toUrl]) {
        writeln("<comment>Running search-replace: {$fromUrl} -> {$toUrl}...</comment>");
        run(sprintf(
            'cd %s && ~/bin/wp search-replace %s %s --all-tables-with-prefix --precise --skip-columns=guid --report-changed-only --url=%s --allow-root',
            escapeshellarg($sharedPath),
            escapeshellarg($fromUrl),
            escapeshellarg($toUrl),
            escapeshellarg('https://' . $toDomain)
        ), ['timeout' => 1800]);
    }

    writeln('<comment>Flushing remote cache and rewrite rules...</comment>');
    run(sprintf('cd %s && ~/bin/wp cache flush --url=%s --allow-root', escapeshellarg($sharedPath), escapeshellarg('https://' . $toDomain)));
    run(sprintf('cd %s && ~/bin/wp rewrite flush --hard --url=%s --allow-root', escapeshellarg($sharedPath), escapeshellarg('https://' . $toDomain)));

    writeln('<comment>Updated multisite domains:</comment>');
    run(sprintf(
        'cd %s && ~/bin/wp site list --fields=blog_id,domain,url --url=%s --allow-root',
        escapeshellarg($sharedPath),
        escapeshellarg('https://' . $toDomain)
    ), ['real_time_output' => true]);

    writeln("<info>Multisite domain changed from {$fromDomain} to {$toDomain}.</info>");
    writeln("<info>Database backup: {$backupPath}</info>");
});
