<?php
/**
 * Run only on a disposable, freshly installed WordPress with direct filesystem access.
 * touch /tmp/wordpress/.rendar-test && php tests/integration.php /tmp/wordpress
 * Requires ZipArchive. Replaces the sandbox's plugin update transient.
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_file( $argv[1] . '/.rendar-test' ) ) {
    exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
define( 'FS_METHOD', 'direct' );
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
spl_autoload_register( static function ( $class ) {
    if ( str_starts_with( $class, 'Rendar\\Updater\\' ) ) {
        require __DIR__ . '/../src/' . basename( str_replace( '\\', '/', $class ) ) . '.php';
    }
} );

function check_fixture( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

$supportsNative = version_compare( $wp_version, '5.8', '>=' );
$slug = 'rendar-updater-fixture';
$file = "$slug/$slug.php";
$uri  = "https://updates.invalid/$slug";
$dir  = WP_PLUGIN_DIR . "/$slug";
$code = "<?php\n/*\nPlugin Name: Local updater fixture\nVersion: 1.0.0\nUpdate URI: $uri\n*/\n";
check_fixture( mkdir( $dir ), 'Fixture directory already exists' );
$zipPath = wp_tempnam();
try {
    delete_site_transient( "rendar_updater_$slug" );
    file_put_contents( WP_PLUGIN_DIR . "/$file", $code );
    $zip = new ZipArchive();
    check_fixture( true === $zip->open( $zipPath, ZipArchive::OVERWRITE ), 'Cannot open zip' );
    $zip->addFromString( $file, str_replace( '1.0.0', '2.0.0', $code ) );
    check_fixture( $zip->close(), 'Cannot build package' );
    $outage = $corrupt = false;
    $requests = $downloads = $native = 0;
    add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $zipPath, $uri, &$outage, &$corrupt, &$requests, &$downloads ) {
        $response = [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'headers' => [], 'body' => '' ];
        if ( str_contains( $url, 'api.wordpress.org/plugins/update-check/' ) ) {
            $response['response']['code'] = $outage ? 503 : 200;
            $response['body'] = '{"plugins":[],"translations":[],"no_update":[]}';
        } elseif ( $url === "$uri/update.json" ) {
            ++$requests;
            check_fixture( 'fixture' === ( $args['headers']['X-Test'] ?? null ), 'Missing feed header' );
            $response['body'] = wp_json_encode( [
                'version' => '2.0.0',
                'sections' => [ 'changelog' => 'Fixture changelog' ],
                'download_url' => "$uri/package.zip",
                'package_sha256' => hash_file( 'sha256', $zipPath ),
            ] );
        } elseif ( $url === "$uri/package.zip" ) {
            ++$downloads;
            check_fixture( 'fixture' === ( $args['headers']['X-Test'] ?? null ), 'Missing download header' );
            copy( $zipPath, $args['filename'] );
            if ( $corrupt ) {
                file_put_contents( $args['filename'], 'invalid' );
            }
        } else {
            $response['response']['code'] = 503;
        }
        return $response;
    }, 10, 3 );
    new Rendar\Updater\NativeUpdater(
        slug: $slug, plugin_basename: $file, version: '1.0.0',
        endpoint: "$uri/update.json", args: [ 'headers' => [ 'X-Test' => 'fixture' ] ]
    );
    add_filter( 'update_plugins_updates.invalid', static function ( $update ) use ( &$native ) {
        ++$native;
        return $update;
    }, 999 );
    wp_clean_plugins_cache();
    wp_update_plugins();
    $state = get_site_transient( 'update_plugins' );
    check_fixture( '2.0.0' === ( $state->response[ $file ]->new_version ?? null ), 'Missing update on first check' );
    if ( $supportsNative ) {
        check_fixture( $uri === $state->response[ $file ]->id, 'Wrong native Update URI' );
    }
    check_fixture( (int) $supportsNative === $native && 1 === $requests, 'Unexpected hook or request count' );
    echo "WordPress $wp_version found the update with one metadata request.\n";
    wp_clean_plugins_cache();
    wp_update_plugins();
    $info = plugins_api( 'plugin_information', [ 'slug' => $slug ] );
    check_fixture( 'Fixture changelog' === ( $info->sections['changelog'] ?? null ), 'Missing changelog' );
    check_fixture( ( $supportsNative ? 2 : 0 ) === $native && 1 === $requests, 'Repeat check bypassed cache' );
    $outage = true;
    delete_site_transient( 'update_plugins' );
    wp_update_plugins();
    $state = get_site_transient( 'update_plugins' );
    check_fixture( '2.0.0' === ( $state->response[ $file ]->new_version ?? null ), 'Missing update during WP.org outage' );
    echo "Update found during WordPress.org 503.\n";
    $outage = false;
    $upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
    $prior = apply_filters( 'upgrader_pre_download', __FILE__, "$uri/package.zip", $upgrader, [ 'plugin' => $file ] );
    check_fixture( is_wp_error( $prior ) && 'rendar_updater_hash' === $prior->get_error_code(), 'Existing download bypassed hash' );
    $corrupt = true;
    $result = $upgrader->download_package( "$uri/package.zip", false, [ "plugin" => $file ] );
    check_fixture( is_wp_error( $result ) && 'rendar_updater_hash' === $result->get_error_code(), 'Expected hash rejection' );
    echo "Corrupt package rejected.\n";
    $corrupt = false;
    wp_clean_plugins_cache();
    wp_update_plugins();
    $upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
    $result = $upgrader->upgrade( $file );
    check_fixture( true === $result && 2 === $downloads, is_wp_error( $result ) ? $result->get_error_message() : 'Upgrade failed' );
    check_fixture( '2.0.0' === get_plugin_data( WP_PLUGIN_DIR . "/$file", false, false )['Version'], 'Wrong installed version' );
    wp_clean_plugins_cache();
    wp_update_plugins();
    $state = get_site_transient( 'update_plugins' );
    check_fixture( ( ! $supportsNative || isset( $state->no_update[ $file ] ) ) && ! isset( $state->response[ $file ] ), 'Upgrade still offered' );
    check_fixture( 1 === $requests, 'Extra metadata requests' );
    echo "Plugin_Upgrader installed 2.0.0, no further update offered.\n";
} finally {
    @unlink( $zipPath );
    @unlink( WP_PLUGIN_DIR . "/$file" );
    @rmdir( $dir );
    wp_clean_plugins_cache();
}
