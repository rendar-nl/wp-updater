# rendar/wp-updater

PHP 8.0+. Geef elke plugin een eigen URL in de header van het hoofdbestand.

```php
/*
Plugin Name: Voorbeeld
Version: 1.0.0
Update URI: https://wp-plugins.rendar.nl/voorbeeld/
*/
require_once __DIR__ . '/vendor/autoload.php';

new \Rendar\Updater\NativeUpdater(
    slug: 'voorbeeld',
    plugin_basename: plugin_basename( __FILE__ ),
    version: '1.0.0'
);
```

Gebruik vanaf 1.1 de klasse NativeUpdater zodat Composer ook bij een eerder
geladen 1.0.x de nieuwe implementatie vindt. De bestaande klasse Updater en
de argumenten endpoint, cache_ttl en args blijven beschikbaar. Registreer
één keer per plugin. Gebruik een unieke slug voor plugins_api en caching.

WordPress 5.8+ kiest de hook via de host van Update URI. De callback controleert
het exacte pluginbestand en geeft de feedversie door. WordPress vergelijkt
die met de geïnstalleerde versie en schrijft response of no_update.
De standaardfeed is https://wp-plugins.rendar.nl/{slug}/update.json.
Een expliciet endpoint mag op een andere host staan. De filters
rendar_updater_base, rendar_updater_endpoint en rendar_updater_metadata
blijven beschikbaar. De standaard cacheduur is 300 seconden. De opties
headers en user_agent gelden voor metadata en ZIP. Een meegeleverde
package_sha256 wordt gecontroleerd tenzij RENDAR_UPDATER_SKIP_HASH aanstaat.

Bij een ontbrekende of onbruikbare header en op oudere WordPress-versies
blijft de transientfilter actief. Als de WordPress.org-controle afbreekt
vóór de laatste transientopslag, verwerkt de updater de openstaande plugins
bij de volgende lezing of bij shutdown. De herstelcode volgt de bestaande
WordPress.org-route plugins/update-check en het plugins-veld in de POST.

## Lokaal testen

Gebruik uitsluitend een lege wegwerpinstallatie met schrijfbare pluginmap,
ZipArchive en een lokaal databaseaccount. De tests wijzigen de updatecache.

```sh
touch /tmp/wordpress/.rendar-test
php tests/compatibility.php /tmp/wordpress
git show v1.0.4:src/Updater.php > /tmp/wordpress/old-updater.php
php tests/compatibility.php /tmp/wordpress /tmp/wordpress/old-updater.php
php tests/integration.php /tmp/wordpress
```

De GitHub-workflows publiceren releases vanaf main en prereleases vanaf
andere branches. Houd voorbereidend werk lokaal tot vrijgave.
