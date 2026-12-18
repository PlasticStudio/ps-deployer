<?php

namespace Deployer;

/** Preserve destination option rows before replacing the database. */
function preserveWordPressOptions($remote = false)
{
    $options = array_merge(get('default_skip_options'), get('skip_options'));
    $options = array_values(array_unique(array_filter(array_map('trim', $options), function ($name) {
        return $name !== '';
    })));

    if (!$options) {
        return null;
    }

    $encodedOptions = base64_encode(json_encode($options, JSON_THROW_ON_ERROR));
    $script = '$options = json_decode(base64_decode(' . var_export($encodedOptions, true) . '), true);' . <<<'PHP'

global $wpdb;
$hex = function ($value) {
    return "X'" . bin2hex($value) . "'";
};
$names = implode(', ', array_map($hex, $options));
$tables = $wpdb->get_col('SHOW TABLES');
if ($wpdb->last_error) {
    throw new RuntimeException('Could not list WordPress tables: ' . $wpdb->last_error);
}
$sql = '';
foreach ($tables as $table) {
    // Include the main options table and each multisite blog's options table.
    if (!preg_match('/^' . preg_quote($wpdb->base_prefix, '/') . '(?:[0-9]+_)?options$/D', $table)) {
        continue;
    }
    $identifier = '`' . str_replace('`', '``', $table) . '`';
    $where = 'BINARY option_name IN (' . $names . ')';
    $rows = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$identifier} WHERE {$where}", ARRAY_A);
    if ($wpdb->last_error) {
        throw new RuntimeException('Could not read skipped options: ' . $wpdb->last_error);
    }
    // Delete first so options absent on the destination remain absent after sync.
    $sql .= "DELETE FROM {$identifier} WHERE {$where};\n";
    foreach ($rows as $row) {
        // Omit option_id: the incoming database may use that ID for another option.
        $values = implode(', ', array_map($hex, [$row['option_name'], $row['option_value'], $row['autoload']]));
        $sql .= "INSERT INTO {$identifier} (option_name, option_value, autoload) VALUES ({$values});\n";
    }
}
if ($sql === '') {
    throw new RuntimeException('No WordPress options tables found; refusing to sync with skip_options set.');
}
$file = tempnam(sys_get_temp_dir(), 'ps-deployer-options-');
if ($file === false) {
    throw new RuntimeException('Could not create skipped options backup.');
}
if (!chmod($file, 0600) || file_put_contents($file, $sql) !== strlen($sql)) {
    unlink($file);
    throw new RuntimeException('Could not write skipped options backup.');
}
echo $file;
PHP;

    $command = wordPressOptionsCommand($remote) . ' eval ' . escapeshellarg($script)
        . ' --skip-plugins --skip-themes --quiet';
    $file = trim($remote ? run($command) : runLocally($command));
    if ($file === '' || $file[0] !== '/' || preg_match('/[\r\n]/', $file)) {
        throw new \RuntimeException('Could not determine skipped options backup path.');
    }
    writeln("<comment>Destination options saved to {$file}; retained here if sync fails.</comment>");

    return $file;
}

/** Restore after URL replacement so skipped values remain byte-for-byte intact. */
function restoreWordPressOptions($file, $remote = false)
{
    if ($file === null) {
        return;
    }

    $command = wordPressOptionsCommand($remote) . ' db import ' . escapeshellarg($file)
        . ' && rm -f ' . escapeshellarg($file);
    if ($remote) {
        run($command, ['timeout' => 1800]);
    } else {
        runLocally($command, ['timeout' => 1800]);
    }
}

function wordPressOptionsCommand($remote)
{
    if ($remote) {
        return 'cd ' . escapeshellarg(get('shared_path')) . ' && ~/bin/wp --allow-root';
    }

    return escapeshellarg(get('local_wp_binary')) . ' --path=' . escapeshellarg(get('local_wp_path'));
}
