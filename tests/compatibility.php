<?php
// Run with the same disposable installation as integration.php.
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_file( $argv[1] . '/.rendar-test' ) ) {
    exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
if ( isset( $argv[2] ) ) {
    require $argv[2]; // An older Composer copy has already defined Updater.
}
require __DIR__ . '/../src/Updater.php';

function verify_update( $ok, $message ) {
    if ( ! $ok ) {
        throw new RuntimeException( $message );
    }
}

$created = $requests = [];
$original = $wp_version;
try {
    add_filter( 'rendar_updater_base', fn() => 'https://base.invalid/' );
    add_filter( 'rendar_updater_endpoint', fn( $url, $slug, $file ) => "$url?file=$file", 10, 3 );
    add_filter( 'rendar_updater_metadata', fn( $data, $slug ) => $data + [ 'name' => $slug ], 10, 2 );
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$requests ) {
        $requests[] = $url;
        verify_update( 'custom' === $args['headers']['User-Agent'], 'User agent' );
        return [ 'response' => [ 'code' => 200 ], 'body' => '{"version":"2.0"}' ];
    }, 10, 3 );
    foreach ( [ 'alpha', 'beta', 'legacy', 'oldwp' ] as $id ) {
        $slug = "fixture-$id";
        $file = "$slug.php";
        $path = WP_PLUGIN_DIR . "/$file";
        $handle = fopen( $path, 'x' );
        verify_update( $handle, 'Existing fixture' );
        $created[ $slug ] = $path;
        fwrite( $handle, "<?php\n/*\nPlugin Name: $slug\n" . ( 'legacy' === $id ? '' : "Update URI: https://shared.invalid/$slug\n" ) . "*/\n" );
        fclose( $handle );
        delete_site_transient( "rendar_updater_$slug" );
        $wp_version = 'oldwp' === $id ? '5.7' : $original;
        $class = 'legacy' === $id ? Rendar\Updater\Updater::class : Rendar\Updater\NativeUpdater::class;
        new $class( slug: $slug, plugin_basename: $file, version: '1.0', endpoint: 'beta' === $id ? 'https://other.invalid/feed' : '',
            cache_ttl: 120, args: [ 'user_agent' => 'custom' ] );
    }
    $wp_version = $original;
    $hook = 'update_plugins_shared.invalid';
    verify_update( false === apply_filters( $hook, false, [], 'foreign.php', [] ) && ! $requests, 'Foreign plugin' );
    foreach ( [ 'alpha', 'beta' ] as $id ) {
        $slug = "fixture-$id";
        $update = apply_filters( $hook, false, [], "$slug.php", [] );
        verify_update( $slug === $update->slug && ! isset( $update->new_version ), 'Shared host' );
        $info = plugins_api( 'plugin_information', [ 'slug' => $slug ] );
        verify_update( $slug === $info->name, 'Filtered metadata' );
    }
    verify_update( [
        'https://base.invalid/fixture-alpha/update.json?file=fixture-alpha.php',
        'https://other.invalid/feed?file=fixture-beta.php',
    ] === $requests, 'Cache, base or endpoint' );
    $state = (object) [ 'checked' => array_fill_keys( array_map( 'basename', $created ), '1.0' ) ];
    $state = apply_filters( 'pre_set_site_transient_update_plugins', $state );
    verify_update( [ 'fixture-legacy.php', 'fixture-oldwp.php' ] === array_keys( $state->response ), 'Legacy fallback' );
    // Recovery can reuse a transient that still contains the previous offer.
    $file = 'fixture-oldwp.php';
    $state->checked[ $file ] = '2.0';
    $state = apply_filters( 'pre_set_site_transient_update_plugins', $state );
    verify_update( ! isset( $state->response[ $file ] ), 'Stale fallback update after upgrade' );
    verify_update( isset( $state->response['fixture-legacy.php'] ), 'Unrelated offer removed' );
    $foreign = (object) [ 'id' => 'other-provider', 'new_version' => '3.0' ];
    $state->response[ $file ] = $foreign;
    $state = apply_filters( 'pre_set_site_transient_update_plugins', $state );
    verify_update( $foreign === $state->response[ $file ], 'Foreign offer removed' );
    verify_update( 4 === count( $requests ), 'Duplicate requests' );
    echo "Compatibility checks passed.\n";
} finally {
    $wp_version = $original;
    foreach ( $created as $slug => $path ) {
        unlink( $path );
        delete_site_transient( "rendar_updater_$slug" );
    }
}
