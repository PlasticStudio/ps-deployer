# WordPress Deployer

## Initial Setup

Run these commands once when setting up a new server.

**`dep sitehost:prepare`**
Runs all preparation steps in order: installs wp-cli, sets up an SSH key, and modifies wp-config.php.

**`dep sitehost:wpcli`**
Checks if wp-cli is installed on the remote server. If not, downloads and installs it to `~/bin/wp`.

**`dep sitehost:ssh`**
Checks for an SSH key on the remote server. If none exists, generates a new one and prints the public key to add as a GitHub deploy key.

**`dep sitehost:config`**
Modifies `wp-config.php` on the remote server. Comments out `WP_DEBUG` and adds a `require_once` for `wp-config-env.php`.

---

## Ongoing Development

**`dep savefromremote:assets`**
Downloads the uploads folder from the remote server to your local machine.

**`dep syncfromremote`**
Pulls a full copy of a remote environment down to your local machine. Prompts you to choose an environment, then syncs the database, runs a URL search-replace, and rsyncs plugins, themes, and uploads. The configured `theme_folder` is excluded from the themes sync so local child theme development is preserved. Requires `local_url` to be set in your host config.

---

## Skipping options during database sync

Set `skip_options` in `deploy.php` after requiring the WordPress recipe:

```php
set('skip_options', [
    'blog_public',
    'my_plugin_api_key',
]);
```

These exact option names are merged with `default_skip_options` (empty by
default). Wildcards are not supported. Both `syncfromremote:db` and
`synctoremote:db` preserve the destination's existing values and autoload settings,
including serialized values, through the database import and URL replacement.
Options absent on the destination remain absent. Other options sync normally.
On multisite, the list applies to each existing site's options table, including
custom table prefixes; network settings in `sitemeta` are not included.

Skipped rows are saved to a private temporary SQL file on the destination and
restored before flushing caches. The file is removed after successful restoration.
If the sync fails, its logged path is retained for recovery with `wp db import`.

## Deployment

**`dep deploy`**
Deploys the theme to the server. On production, you will be asked to confirm before anything runs. Uploads `wp-config-env.php`, runs the standard Deployer release steps, creates a symlink from the theme directory to the current release, and synchronises optional `php_config` values to `/container/config/php/conf.d/ps-custom.ini`.

PHP settings can be configured per host and are only written when they differ.
For a WordPress site that handles larger uploads and heavier imports, use:

```php
host('wordpress.example.com')
    ->set('labels', ['stage' => 'prod'])
    ->set('http_user', 'wordpressuser')
    ->set('remote_user', 'wordpressuser')
    ->set('php_config', [
        'memory_limit' => '512M',
        'upload_max_filesize' => '256M',
        'post_max_size' => '300M',
        'max_execution_time' => '300',
        'max_input_time' => '300',
        'max_input_vars' => '5000',
        'max_file_uploads' => '50',
    ]);
```

`post_max_size` is intentionally higher than `upload_max_filesize` to leave
room for the rest of the request payload.

## WordPress multisite

Multisite mode is detected automatically when `local_url` is an array. After
requiring `ps_wordpress.php`, set `local_url` and each host's `site_url` to arrays
in matching order, with the primary site first:

```php
set('local_url', ['example.local', 'second.local']);
host('uat.example.com')
    ->set('site_url', ['example.uat.example.com', 'second.uat.example.com'])
    ->set('labels', ['stage' => 'uat']);
```

Bare local domains use HTTP; bare remote domains use HTTPS. Include a scheme to
override either default. Both arrays must have the same non-zero entry count.

`dep syncfromremote stage=uat` and `dep synctoremote stage=uat` use network-aware
database sync when `local_url` is an array. They repair the network and blog domains
before WordPress boots, then replace serialized URLs across all tables while
preserving GUIDs. Database exports retain the configured table exclusions. Remote
sync confirmation uses the primary domain, and the existing production confirmation
and backup steps still apply. Single-site projects retain their existing behavior.

The public `syncfromremote:db`, `synctoremote:db`, and `synctoremote:confirm`
tasks also detect the mode when invoked individually. `ps_wordpress.php` dispatches
them to matching `wordpress:singlesite:*` tasks in `ps_wordpress_singlesite.php` or
`wordpress:multisite:*` tasks in `ps_wordpress_multisite.php`. Uploads, plugins,
themes, and other shared tasks stay in the main recipe.

Both databases must already be multisite networks, with matching site mappings
and environment-specific `DOMAIN_CURRENT_SITE` constants. Convert an existing
single-site database before using multisite sync. Do not define `WP_HOME` or
`WP_SITEURL` globally: these override every subsite's database URLs. Use host-only
cookies (`COOKIE_DOMAIN = false`) for mapped domains and install multisite Apache
rewrite rules.

`dep changemultisitedomain stage=uat` changes one remote network/site domain. It
requires exactly one host, validates the new `DOMAIN_CURRENT_SITE` first, asks for
the destination domain as confirmation, and exports a backup before changing any
data. It replaces URL forms (including `www`) without replacing bare domains in
email addresses. This task does not configure DNS, TLS, or the web server.
