<?php
defined('ABSPATH') || exit;

/**
 * Spis komponentów z wersjami do sekcji `security`: rdzeń, wtyczki i motywy. Hub
 * porównuje go ze swoją kopią bazy znanych podatności, więc nowa dziura w starej
 * wersji wychodzi bez uruchamiania czegokolwiek po stronie klienta.
 *
 * Wyłączone wtyczki i motywy też są w spisie: ich pliki leżą na serwerze i dają się
 * wywołać wprost. Spis jedzie wyłącznie w `security`, a hub przyjmuje go tylko
 * z podpisanej odpowiedzi, bo lista „co i w jakiej wersji" to mapa ataku.
 */
final class Calmfox_Watch_Inventory {

	/** Sufit huba: dłuższy spis odrzuca w całości, więc nie ma po co go wysyłać. */
	const MAX_ENTRIES = 3000;

	/**
	 * Hub odrzuca odpowiedź ponad 256 kB i czyta to jak milczenie pakietu, czyli otwiera
	 * alarm o niedostępnej stronie. Reszta sekcji waży do około 40 kB (200 wpisów historii),
	 * a brak spisu jest uczciwy: panel mówi wtedy „brak spisu", zamiast budzić ludzi.
	 */
	const MAX_BYTES = 200000;

	/** @return array<int, array<string, mixed>>|null */
	public static function collect(): ?array {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH.'wp-admin/includes/plugin.php';
		}

		$plugins = array();
		foreach (get_plugins() as $file => $data) {
			$plugins[] = array(
				'slug'    => self::plugin_slug((string) $file),
				'version' => (string) ($data['Version'] ?? ''),
				// Sprawdza też aktywację sieciową na multisite.
				'active'  => is_plugin_active((string) $file),
			);
		}

		$current = array(get_stylesheet(), get_template()); // motyw potomny żyje z plików rodzica
		$themes  = array();
		foreach (wp_get_themes() as $slug => $theme) {
			$themes[] = array(
				'slug'    => (string) $slug,
				'version' => (string) $theme->get('Version'),
				'active'  => in_array((string) $slug, $current, true),
			);
		}

		return self::build((string) get_bloginfo('version'), $plugins, $themes);
	}

	/**
	 * Slug wtyczki to jej katalog, a przy wtyczce jednoplikowej nazwa pliku bez `.php`.
	 * Tak samo nazywa ją wordpress.org, a więc i bazy podatności.
	 */
	public static function plugin_slug(string $file): string {
		$parts = explode('/', $file);

		return count($parts) > 1 ? $parts[0] : basename($file, '.php');
	}

	/**
	 * @param array<int, array{slug: string, version: string, active: bool}> $plugins
	 * @param array<int, array{slug: string, version: string, active: bool}> $themes
	 *
	 * @return array<int, array<string, mixed>>|null null = spis jest za duży albo pusty
	 */
	public static function build(string $core, array $plugins, array $themes): ?array {
		$entries = array();
		if ('' !== trim($core)) {
			$entries[] = array('type' => 'core', 'name' => 'wordpress', 'version' => trim($core));
		}
		foreach (array_merge(self::components('plugin', $plugins), self::components('theme', $themes)) as $entry) {
			$entries[] = $entry;
		}

		if (array() === $entries || count($entries) > self::MAX_ENTRIES) {
			return null;
		}
		$encoded = wp_json_encode($entries);

		return false === $encoded || strlen((string) $encoded) > self::MAX_BYTES ? null : $entries;
	}

	/**
	 * @param array<int, array{slug: string, version: string, active: bool}> $items
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function components(string $type, array $items): array {
		$out = array();
		foreach ($items as $item) {
			$version = trim($item['version']);
			if ('' === $item['slug'] || '' === $version) {
				continue; // bez numeru wersji nie ma czego porównywać
			}
			$slug = $item['slug'];
			if (isset($out[$slug])) {
				// Dwa pliki wtyczki w jednym katalogu to dla baz podatności jeden komponent.
				$out[$slug]['active'] = $out[$slug]['active'] || $item['active'];
				continue;
			}
			$out[$slug] = array('type' => $type, 'name' => $slug, 'version' => $version, 'active' => $item['active']);
		}
		ksort($out);

		return array_values($out);
	}
}
