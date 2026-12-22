<?php
declare( strict_types=1 );

namespace Rendar\Updater;
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class NativeUpdater {
    private static array $clients = [];
    private ?string $host = null;
    private static array $pending = [];
    private string $slug;
    private string $pluginBasename;
    private string $version;
    private string $endpoint;
    private int $cacheTtl;
    private array $args;
    private string $transientKey;
    private const DEFAULT_BASE = 'https://wp-plugins.rendar.nl';


    public function __construct( string $slug, string $plugin_basename, string $version, string $endpoint = '', int $cache_ttl = 300, array $args = [] ) {
        $this->slug           = $slug;
        $this->pluginBasename = $plugin_basename;
        $this->version        = $version;
        $this->cacheTtl       = $cache_ttl;
        $this->args           = $args;
        $this->transientKey   = 'rendar_updater_' . sanitize_key( $slug );

        if ( $endpoint === '' ) {
            $base = rtrim( (string) apply_filters( 'rendar_updater_base', self::DEFAULT_BASE, $slug, $plugin_basename ), '/' );
            $this->endpoint = $base . '/' . $slug . '/update.json';
        } else {
            $this->endpoint = $endpoint;
        }

        // The header determines the hook. The feed can live on another host.
        global $wp_version;
        if ( version_compare( $wp_version ?? '0', '5.8', '>=' ) && defined( 'WP_PLUGIN_DIR' ) ) {
            $file = WP_PLUGIN_DIR . '/' . $plugin_basename;
            if ( is_readable( $file ) ) {
                $uri = get_file_data( $file, [ 'uri' => 'Update URI' ] )['uri'];
                $this->host = wp_parse_url( esc_url_raw( $uri ), PHP_URL_HOST ) ?: null;
            }
        }
        if ( isset( self::$clients[ $plugin_basename ] ) ) {
            return;
        }
        self::$clients[ $plugin_basename ] = $this;
        if ( $this->host ) {
            add_filter( 'update_plugins_' . $this->host, [ $this, 'nativeUpdate' ], 10, 4 );
        } else {
            add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'filterUpdateTransient' ] );
        }
        add_filter( 'pre_http_request', [ self::class, 'trackCheck' ], PHP_INT_MAX, 3 );
        add_filter( 'pre_set_site_transient_update_plugins', [ self::class, 'clearCheck' ], 1 );
        add_filter( 'site_transient_update_plugins', [ self::class, 'recoverCheck' ] );
        add_action( 'shutdown', [ self::class, 'finishCheck' ] );
        add_filter( 'plugins_api', [ $this, 'filterPluginsApi' ], 10, 3 );
        add_filter( 'upgrader_pre_download', [ $this, 'filterUpgraderPreDownload' ], 10, 4 );
    }

    public function nativeUpdate( $update, $data, $file, $locales ) {
        if ( $file !== $this->pluginBasename || $update !== false ) {
            return $update;
        }
        unset( self::$pending[ $file ] );
        return $this->payload() ?? false;
    }

    // Core writes last_checked before its POST, then exits without a final
    // transient write on transport errors or non-200 responses.
    public static function trackCheck( $pre, $args, $url ) {
        if ( preg_match( '~^https?://api\.wordpress\.org/plugins/update-check/[^/]+/$~', $url )
            && is_string( $args['body']['plugins'] ?? null ) ) {
            $request = json_decode( $args['body']['plugins'], true );
            foreach ( self::$clients as $file => $client ) {
                $plugin = $request['plugins'][ $file ] ?? null;
                if ( isset( $plugin['Version'] ) ) {
                    self::$pending[ $file ] = [ $client, $plugin ];
                }
            }
        }
        return $pre;
    }

    public static function clearCheck( $t ) {
        // Older core versions omit checked on the first successful check.
        foreach ( self::$pending as $file => [ $client, $plugin ] ) {
            if ( ! $client->host && is_object( $t ) ) {
                $t->checked[ $file ] ??= $plugin['Version'];
            }
        }
        self::$pending = [];
        return $t;
    }

    public static function finishCheck(): void {
        if ( self::$pending ) {
            get_site_transient( 'update_plugins' );
        }
    }

    public static function recoverCheck( $t ) {
        if ( ! self::$pending ) {
            return $t;
        }
        $pending = self::$pending;
        self::$pending = [];
        $t = is_object( $t ) ? $t : new \stdClass();
        foreach ( $pending as $file => [ $client, $plugin ] ) {
            if ( ! $client->host ) {
                $t->checked[ $file ] = $plugin['Version'];
                continue; // The legacy filter runs on the write below.
            }
            $update = $client->payload();
            if ( ! $update ) {
                continue;
            }
            $update->id = $plugin['UpdateURI'] ?? $client->slug;
            $update->new_version = $update->version;
            $t->checked[ $file ] = $plugin['Version'];
            unset( $t->response[ $file ], $t->no_update[ $file ] );
            $bucket = version_compare( $update->version, $plugin['Version'], '>' ) ? 'response' : 'no_update';
            $t->{$bucket}[ $file ] = $update;
        }
        set_site_transient( 'update_plugins', $t );
        return $t;
    }

    public function filterUpdateTransient( $t ) {
        if ( $this->host || ! is_object( $t ) || ! isset( $t->checked[ $this->pluginBasename ] ) ) {
            return $t;
        }
        $u = $this->payload();
        $installed = $t->checked[ $this->pluginBasename ];
        $installed = is_string( $installed ) && $installed !== '' ? $installed : $this->version;
        if ( $u && version_compare( $u->version, $installed, '>' ) ) {
            $u->new_version = $u->version;
            $t->response[ $this->pluginBasename ] = $u;
        } elseif ( $u && ( $t->response[ $this->pluginBasename ]->id ?? null ) === $this->slug ) {
            // A recovered transient may still offer a version that is already installed.
            unset( $t->response[ $this->pluginBasename ] );
        }
        return $t;
    }

    private function payload(): ?object {
        $m = $this->getMetadata();
        $rv = (string) ( $m['version'] ?? '' );
        if ( $rv === '' ) {
            return null;
        }
        $u = (object) [ 'id'           => $this->slug,
                        'slug'         => $this->slug,
                        'plugin'       => $this->pluginBasename,
                        'version'      => $rv,
                        'url'          => (string) ( $m['homepage'] ?? '' ),
                        'package'      => (string) ( $m['download_url'] ?? '' ),
                        'tested'       => (string) ( $m['tested'] ?? '' ),
                        'requires_php' => (string) ( $m['requires_php'] ?? '' )
        ];
        if ( ! empty( $m['banners']['low'] ) ) {
            $u->banners = [ 'low' => $m['banners']['low'], 'high' => $m['banners']['high'] ?? $m['banners']['low'] ];
        }
        return $u;
    }

    public function filterPluginsApi( $r, string $a, $args ) {
        if ( $a !== 'plugin_information' || ! isset( $args->slug ) || $args->slug !== $this->slug ) {
            return $r;
        }
        $m = $this->getMetadata();
        if ( ! $m ) {
            return $r;
        }
        $i                = new \stdClass();
        $i->name          = (string) ( $m['name'] ?? $this->slug );
        $i->slug          = $this->slug;
        $i->version       = (string) ( $m['version'] ?? '' );
        $i->author        = (string) ( $m['author'] ?? '' );
        $i->homepage      = (string) ( $m['homepage'] ?? '' );
        $i->requires      = (string) ( $m['requires'] ?? '' );
        $i->tested        = (string) ( $m['tested'] ?? '' );
        $i->requires_php  = (string) ( $m['requires_php'] ?? '' );
        $i->sections      = (array) ( $m['sections'] ?? [] );
        $i->download_link = (string) ( $m['download_url'] ?? '' );
        $i->banners       = ! empty( $m['banners'] ) ? (array) $m['banners'] : [];

        return $i;
    }

    public function filterUpgraderPreDownload( $reply, $package, $upgrader, $extra ) {
        if ( is_wp_error( $reply ) || ( isset( $extra['plugin'] ) && $extra['plugin'] !== $this->pluginBasename )
            || ( isset( $extra['type'] ) && $extra['type'] !== 'plugin' ) ) {
            return $reply;
        }
        $m = $this->getMetadata();
        if ( ! $m ) {
            return $reply;
        }
        $url = (string) ( $m['download_url'] ?? '' );
        $sha = (string) ( $m['package_sha256'] ?? '' );
        if ( ! $url || (string) $package !== $url ) {
            return $reply;
        }
        // A previous downloader can supply a file. Verify it too, without
        // deleting a temporary file owned by another callback.
        if ( false !== $reply ) {
            return $this->verifyPackage( $reply, $sha );
        }
        $tmp = wp_tempnam( $url );
        if ( ! $tmp ) {
            return new \WP_Error( 'rendar_updater_tmp', 'Could not create a temporary file for download.' );
        }
        $h = [ 'Accept' => 'application/zip,*/*;q=0.1' ];
        if ( ! empty( $this->args['headers'] ) && is_array( $this->args['headers'] ) ) {
            $h = array_merge( $h, $this->args['headers'] );
        }
        if ( ! empty( $this->args['user_agent'] ) ) {
            $h['User-Agent'] = (string) $this->args['user_agent'];
        }
        $resp = wp_remote_get( $url, [ 'timeout' => 60, 'stream' => true, 'filename' => $tmp, 'headers' => $h ] );
        if ( is_wp_error( $resp ) ) {
            @unlink( $tmp );

            return $resp;
        }
        $code = (int) wp_remote_retrieve_response_code( $resp );
        if ( $code < 200 || $code >= 300 ) {
            @unlink( $tmp );

            return new \WP_Error( 'rendar_updater_http', 'Download failed with HTTP ' . $code );
        }
        $result = $this->verifyPackage( $tmp, $sha );
        if ( is_wp_error( $result ) ) {
            @unlink( $tmp );
        }
        return $result;
    }

    private function verifyPackage( $path, string $sha ) {
        if ( $sha === '' || ( defined( 'RENDAR_UPDATER_SKIP_HASH' ) && RENDAR_UPDATER_SKIP_HASH ) ) {
            return $path;
        }
        $hash = is_string( $path ) && is_file( $path ) ? hash_file( 'sha256', $path ) : false;
        if ( ! is_string( $hash ) || ! hash_equals( $sha, $hash ) ) {
            return new \WP_Error( 'rendar_updater_hash', 'Package integrity check failed (sha256 mismatch).' );
        }
        return $path;
    }

    private function getMetadata(): ?array {
        $c = get_site_transient( $this->transientKey );
        if ( isset( $c['plugin'] ) && $c['plugin'] !== $this->pluginBasename ) {
            $c = false;
        }
        if ( is_array( $c ) && ! empty( $c['_ts'] ) && ( time() - (int) $c['_ts'] < $this->cacheTtl ) ) {
            return $c['data'] ?? null;
        }
        $ep = apply_filters( 'rendar_updater_endpoint', $this->endpoint, $this->slug, $this->pluginBasename );
        $h  = [ 'Accept' => 'application/json' ];
        if ( ! empty( $this->args['headers'] ) && is_array( $this->args['headers'] ) ) {
            $h = array_merge( $h, $this->args['headers'] );
        }
        if ( ! empty( $this->args['user_agent'] ) ) {
            $h['User-Agent'] = (string) $this->args['user_agent'];
        }
        $r = wp_remote_get( $ep, [ 'timeout' => 10, 'headers' => $h ] );
        if ( is_wp_error( $r ) ) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code( $r );
        if ( $code < 200 || $code >= 300 ) {
            return null;
        }
        $body = wp_remote_retrieve_body( $r );
        $j    = json_decode( (string) $body, true );
        if ( ! is_array( $j ) ) {
            return null;
        }
        $j = apply_filters( 'rendar_updater_metadata', $j, $this->slug, $this->pluginBasename );
        set_site_transient( $this->transientKey, [ '_ts' => time(), 'data' => $j, 'plugin' => $this->pluginBasename ], $this->cacheTtl );

        return $j;
    }
}

// Bind the legacy name to this copy before another Composer loader can
// resolve it to a different vendor directory (including 1.1.0).
if ( ! class_exists( Updater::class, false ) ) {
    require_once __DIR__ . '/Updater.php';
}
