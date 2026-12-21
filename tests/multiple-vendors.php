<?php
declare( strict_types=1 );

use Rendar\Updater\NativeUpdater;
use Rendar\Updater\Updater;

define( 'ABSPATH', __DIR__ );
$copy = sys_get_temp_dir() . '/updater-' . bin2hex( random_bytes( 8 ) );
mkdir( $copy );
try {
    foreach ( [ 'NativeUpdater', 'Updater' ] as $class ) {
        copy( __DIR__ . "/../src/$class.php", "$copy/$class.php" );
    }
    require __DIR__ . '/../src/NativeUpdater.php';
    if ( ! class_exists( Updater::class, false ) ) {
        throw new RuntimeException( 'A later autoloader can hijack the legacy name' );
    }
    require "$copy/Updater.php";
    if ( ! is_subclass_of( Updater::class, NativeUpdater::class ) ) {
        throw new RuntimeException( 'Legacy class does not use the first native implementation' );
    }
    echo "Two vendor directories passed.\n";
} finally {
    unlink( "$copy/NativeUpdater.php" );
    unlink( "$copy/Updater.php" );
    rmdir( $copy );
}
