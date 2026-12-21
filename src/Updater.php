<?php
declare( strict_types=1 );

namespace Rendar\Updater;

if ( ! class_exists( NativeUpdater::class, false ) ) {
    require_once __DIR__ . '/NativeUpdater.php';
}

// Keep direct includes and the original Composer entry point working.
if ( ! class_exists( Updater::class, false ) ) {
    final class Updater extends NativeUpdater {}
}
