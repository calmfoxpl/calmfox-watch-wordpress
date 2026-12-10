<?php
defined('ABSPATH') || exit;

/**
 * Ślady utrwalenia się po włamaniu, których nie widać w nadzorze nad administratorami:
 * pliki wykonywalne tam, gdzie powinny leżeć obrazy (DEV-452), obce pliki PHP obok
 * index.php, konta z pełnymi uprawnieniami bez roli „administrator”, hasła aplikacji,
 * nowe tabele i nowe zadania cron (DEV-459).
 *
 * Zasady, które trzymają tę klasę w granicach WTYCZKI.md:
 * - liczymy i porównujemy, nie czytamy treści plików i nie wysyłamy ścieżek z uploadów;
 * - do huba jadą liczby i odciski (HMAC z sekretu instalacji), bez loginów, bez nazw
 *   tabel i bez argumentów zadań. Wyjątek: nazwy obcych plików PHP w katalogu głównym
 *   (najwyżej pięć) i nazwy ról, bo bez nich człowiek nie wie, czego szukać;
 * - pierwszy odczyt NIE jest uznawany za zaufany: zastane pliki dają ostrzeżenie, dopóki
 *   człowiek ich nie potwierdzi. Hub trzyma własny punkt odniesienia, więc potwierdzenie
 *   w kokpicie nie gasi alarmu w hubie (przejęte konto administratora mogłoby kliknąć).
 */
final class Calmfox_Watch_Footprint {

	const BASELINE = 'calmfox_watch_files_baseline';

	/** Rozszerzenia, które serwer potrafi wykonać jako PHP; także podwójne (x.php.jpg). */
	const EXECUTABLE = '/\.(php[0-9]?|phtml|phar|pht)(\.[a-z0-9]{1,5})?$/i';

	/** Pliki zmieniające sposób wykonywania PHP, gdy leżą w uploadach. */
	const CONFIG_FILES = array('.htaccess', '.user.ini', 'php.ini');

	/** Pliki PHP katalogu głównego z dystrybucji WordPressa i to, co tam legalnie dokłada świat. */
	const ROOT_KNOWN = array(
		'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config.php',
		'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php',
		'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
		// Zapora Wordfence wpina się przez auto_prepend_file właśnie tym plikiem.
		'wordfence-waf.php',
	);

	/**
	 * Uprawnienia równoznaczne z wykonaniem kodu albo pełną władzą nad stroną.
	 * Świadomie bez edit_users i promote_users: ma je kierownik sklepu WooCommerce
	 * i każdy sklep świeciłby się na żółto.
	 */
	const CRITICAL_CAPS = array(
		'manage_options', 'install_plugins', 'activate_plugins', 'edit_plugins', 'delete_plugins',
		'update_plugins', 'install_themes', 'edit_themes', 'update_core', 'manage_network', 'manage_sites',
	);

	/** Granice skanu: strona z setkami tysięcy miniatur nie może zamulić odpowiedzi. */
	const MAX_ENTRIES = 200000;
	const MAX_SECONDS = 3.0;

	/** @var callable|null Zegar podmieniany w testach (mikrosekundy jak microtime(true)). */
	public static $clock = null;

	// ---------------------------------------------------------------- pliki

	/**
	 * Przegląd katalogu bez czytania treści plików. Dowiązań symbolicznych nie
	 * odwiedzamy (pętla albo wyjście poza stronę), ale je liczymy: w uploadach
	 * nie mają czego szukać.
	 *
	 * @return array{count: int, configs: int, links: int, newest: ?int, truncated: bool}
	 */
	public static function scan(string $root, int $max_entries = self::MAX_ENTRIES, float $max_seconds = self::MAX_SECONDS): array {
		$result = array('count' => 0, 'configs' => 0, 'links' => 0, 'newest' => null, 'truncated' => false);
		if (!is_dir($root)) {
			return $result;
		}
		$deadline = self::now() + $max_seconds;
		$stack    = array(rtrim($root, '/'));
		$seen     = 0;

		while (array() !== $stack) {
			$dir     = array_pop($stack);
			$entries = @scandir($dir);
			if (false === $entries) {
				continue; // nieczytelny katalog: nie zgadujemy, co w nim jest
			}
			foreach ($entries as $name) {
				if ('.' === $name || '..' === $name) {
					continue;
				}
				if (++$seen > $max_entries || self::now() > $deadline) {
					$result['truncated'] = true;

					return $result;
				}
				$path = $dir.'/'.$name;
				if (is_link($path)) {
					$result['links']++;
					continue;
				}
				if (is_dir($path)) {
					$stack[] = $path;
					continue;
				}
				$lower = strtolower($name);
				if (in_array($lower, self::CONFIG_FILES, true)) {
					$result['configs']++;
				} elseif (preg_match(self::EXECUTABLE, $name)) {
					$result['count']++;
				} else {
					continue;
				}
				$mtime = @filemtime($path);
				if (false !== $mtime && (null === $result['newest'] || $mtime > $result['newest'])) {
					$result['newest'] = (int) $mtime;
				}
			}
		}

		return $result;
	}

	/**
	 * Pliki wykonywalne w katalogu głównym spoza dystrybucji. Tylko jeden poziom:
	 * podkatalogi to wp-admin, wp-includes i wp-content, każdy z własnym nadzorem.
	 *
	 * @return array{names: array<int, string>, newest: ?int}
	 */
	public static function root_unknown(string $root): array {
		$names  = array();
		$newest = null;
		$entries = @scandir($root);
		foreach (false === $entries ? array() : $entries as $name) {
			$path = rtrim($root, '/').'/'.$name;
			if (!preg_match(self::EXECUTABLE, $name) || in_array(strtolower($name), self::ROOT_KNOWN, true) || !is_file($path)) {
				continue;
			}
			$names[] = $name;
			$mtime   = @filemtime($path);
			if (false !== $mtime && (null === $newest || $mtime > $newest)) {
				$newest = (int) $mtime;
			}
		}
		sort($names);

		return array('names' => $names, 'newest' => $newest);
	}

	/**
	 * Ocena względem punktu odniesienia zatwierdzonego przez człowieka.
	 *
	 * - Brak punktu i nic nie znaleziono: czysty stan staje się punktem (nie ma czego potwierdzać).
	 * - Brak punktu, a pliki są: ostrzeżenie, dopóki ktoś ich nie potwierdzi.
	 * - Przybyło plików albo jest nowszy niż potwierdzony: ostrzeżenie.
	 * - Ubyło i nic nowego: punkt schodzi w dół (sprzątanie nie wymaga klikania).
	 *
	 * @param array{count: int, newest: ?int} $current
	 * @param array{count: int, newest: ?int}|null $baseline
	 *
	 * @return array{status: string, fresh: int, baseline: ?array{count: int, newest: ?int}}
	 */
	public static function evaluate(array $current, ?array $baseline): array {
		$count  = (int) $current['count'];
		$newest = isset($current['newest']) ? (int) $current['newest'] : null;

		if (null === $baseline) {
			return 0 === $count
				? array('status' => 'ok', 'fresh' => 0, 'baseline' => array('count' => 0, 'newest' => null))
				: array('status' => 'warn', 'fresh' => $count, 'baseline' => null);
		}

		$known       = (int) $baseline['count'];
		$known_until = isset($baseline['newest']) ? (int) $baseline['newest'] : null;
		$newer       = null !== $newest && (null === $known_until || $newest > $known_until);

		if ($count > $known || $newer) {
			return array('status' => 'warn', 'fresh' => max(1, $count - $known), 'baseline' => $baseline);
		}
		if ($count < $known) {
			return array('status' => 'ok', 'fresh' => 0, 'baseline' => array('count' => $count, 'newest' => $newest));
		}

		return array('status' => 'ok', 'fresh' => 0, 'baseline' => $baseline);
	}

	/** @return array<string, array{count: int, newest: ?int}> */
	public static function baselines(): array {
		$stored = get_option(self::BASELINE, array());

		return is_array($stored) ? $stored : array();
	}

	/** @param array{count: int, newest: ?int}|null $baseline */
	private static function store_baseline(string $key, ?array $baseline): void {
		$all = self::baselines();
		if (null === $baseline) {
			unset($all[$key]);
		} else {
			$all[$key] = array('count' => (int) $baseline['count'], 'newest' => $baseline['newest']);
		}
		update_option(self::BASELINE, $all, false);
	}

	/**
	 * Potwierdzenie z kokpitu: obecny stan staje się znany. Pliki zostają na miejscu.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function accept(string $check_id): array {
		if ('uploads_php' === $check_id) {
			$scan = self::scan(self::uploads_dir());
			self::store_baseline('uploads', array('count' => $scan['count'] + $scan['configs'], 'newest' => $scan['newest']));
		} elseif ('root_php' === $check_id) {
			$root = self::root_unknown(ABSPATH);
			self::store_baseline('root', array('count' => count($root['names']), 'newest' => $root['newest']));
		} else {
			return array('ok' => false, 'message' => __('Tej pozycji nie da się potwierdzić.', 'calmfox-watch'));
		}

		return array('ok' => true, 'message' => __('Obecne pliki uznane za znane. Ostrzeżenie wróci, gdy pojawi się kolejny.', 'calmfox-watch'));
	}

	public static function uploads_dir(): string {
		$upload = function_exists('wp_upload_dir') ? wp_upload_dir(null, false) : array();

		return !empty($upload['basedir']) ? (string) $upload['basedir'] : WP_CONTENT_DIR.'/uploads';
	}

	/**
	 * Blok `files` sekcji security: surowe liczby dla huba, który ocenia przyrost
	 * po swojemu. Bez ścieżek.
	 *
	 * @return array<string, mixed>
	 */
	public static function files_block(array $uploads, array $root): array {
		return array(
			'uploadsExecutable' => $uploads['count'],
			'uploadsConfigs'    => $uploads['configs'],
			'uploadsLinks'      => $uploads['links'],
			'uploadsNewest'     => null !== $uploads['newest'] ? gmdate('c', $uploads['newest']) : null,
			'uploadsTruncated'  => $uploads['truncated'],
			'rootUnknown'       => count($root['names']),
			'rootNewest'        => null !== $root['newest'] ? gmdate('c', $root['newest']) : null,
		);
	}

	/**
	 * Oba checki plikowe naraz, bo blok `files` i checki muszą pochodzić z tego samego przeglądu.
	 *
	 * @return array{checks: array<int, array<string, mixed>>, files: array<string, mixed>}
	 */
	public static function file_checks(): array {
		$uploads_dir = self::uploads_dir();
		$uploads     = self::scan($uploads_dir);
		$root        = self::root_unknown(ABSPATH);
		$baselines   = self::baselines();

		$up = self::evaluate(array('count' => $uploads['count'] + $uploads['configs'], 'newest' => $uploads['newest']), $baselines['uploads'] ?? null);
		$rt = self::evaluate(array('count' => count($root['names']), 'newest' => $root['newest']), $baselines['root'] ?? null);
		// Punkt odniesienia zapisujemy tylko wtedy, gdy ocena go zmieniła (czysty start, sprzątanie).
		if ($up['baseline'] !== ($baselines['uploads'] ?? null)) {
			self::store_baseline('uploads', $up['baseline']);
		}
		if ($rt['baseline'] !== ($baselines['root'] ?? null)) {
			self::store_baseline('root', $rt['baseline']);
		}

		$relative = 0 === strpos($uploads_dir, ABSPATH) ? rtrim(substr($uploads_dir, strlen(ABSPATH)), '/') : 'wp-content/uploads';

		return array(
			'checks' => array(self::uploads_check($uploads, $up, $relative), self::root_check($root, $rt)),
			'files'  => self::files_block($uploads, $root),
		);
	}

	/** @return array<string, mixed> */
	public static function uploads_check(array $scan, array $verdict, string $relative): array {
		$label = __('Pliki wykonywalne w katalogu uploadów', 'calmfox-watch');
		$total = $scan['count'] + $scan['configs'];
		$suffix = $scan['truncated'] ? ' '.__('Katalog jest duży, przejrzeliśmy jego część.', 'calmfox-watch') : '';

		if ('ok' === $verdict['status']) {
			return array('id' => 'uploads_php', 'status' => 'ok', 'label' => $label,
				'detail' => (0 === $total
					? __('Brak plików PHP i plików zmieniających działanie PHP.', 'calmfox-watch')
					/* translators: %d: liczba */
					: sprintf(__('Znane i potwierdzone pliki: %d.', 'calmfox-watch'), $total)).$suffix);
		}

		$parts = array();
		if ($scan['count'] > 0) {
			/* translators: %d: liczba */
			$parts[] = sprintf(__('pliki PHP: %d', 'calmfox-watch'), $scan['count']);
		}
		if ($scan['configs'] > 0) {
			/* translators: %d: liczba */
			$parts[] = sprintf(__('pliki .htaccess lub .user.ini: %d', 'calmfox-watch'), $scan['configs']);
		}
		$when = null !== $scan['newest']
			/* translators: %s: data */
			? ' '.sprintf(__('Najnowszy zmieniony %s.', 'calmfox-watch'), gmdate('Y-m-d H:i', $scan['newest']).' UTC') : '';

		return array('id' => 'uploads_php', 'status' => 'warn', 'label' => $label,
			'detail'  => sprintf(
				/* translators: 1: lista liczb */
				__('W katalogu na obrazy i dokumenty są pliki, które serwer może wykonać (%1$s). Tak najczęściej wygląda ślad udanego włamania, czasem to pliki wtyczki.', 'calmfox-watch'),
				implode(', ', $parts)).$when.$suffix,
			'fix'     => __('Obejrzyj pliki poleceniem obok. Nieznane usuń i zmień hasła administratorów. Jeśli to pliki Twojej wtyczki, potwierdź je przyciskiem obok.', 'calmfox-watch'),
			'command' => Calmfox_Watch_Checks::command('find '.Calmfox_Watch_Checks::quote_path($relative)
				." -type f \\( -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -name .htaccess -o -name .user.ini \\) -ls"));
	}

	/** @return array<string, mixed> */
	public static function root_check(array $root, array $verdict): array {
		$label = __('Obce pliki PHP w katalogu głównym', 'calmfox-watch');
		$count = count($root['names']);
		if ('ok' === $verdict['status']) {
			return array('id' => 'root_php', 'status' => 'ok', 'label' => $label,
				'detail' => 0 === $count
					? __('Tylko pliki z dystrybucji WordPressa.', 'calmfox-watch')
					/* translators: %d: liczba */
					: sprintf(__('Znane i potwierdzone pliki spoza dystrybucji: %d.', 'calmfox-watch'), $count));
		}
		$shown = array_map(static function (string $name): string {
			return mb_substr(preg_replace('/[^\x20-\x7E]/', '?', $name), 0, 60);
		}, array_slice($root['names'], 0, 5));

		return array('id' => 'root_php', 'status' => 'warn', 'label' => $label,
			'detail'  => sprintf(
				/* translators: 1: liczba, 2: nazwy plików */
				__('Obok index.php leżą pliki PHP spoza dystrybucji WordPressa (%1$d): %2$s.', 'calmfox-watch'),
				$count, implode(', ', $shown).($count > 5 ? ', …' : '')),
			'fix'     => __('Sprawdź, skąd się wzięły. Pliki weryfikacji usług i narzędzi hostingu bywają legalne, wtedy potwierdź je przyciskiem obok. Nieznane usuń i zmień hasła administratorów.', 'calmfox-watch'),
			'command' => "find . -maxdepth 1 -type f -iname '*.php*' -ls");
	}

	// ---------------------------------------------------------------- uprawnienia

	/**
	 * Role inne niż administrator, które mają uprawnienie krytyczne.
	 *
	 * @param array<string, array{capabilities?: array<string, mixed>}> $roles
	 *
	 * @return array<int, string>
	 */
	public static function privileged_roles(array $roles): array {
		$out = array();
		foreach ($roles as $key => $role) {
			foreach ((array) ($role['capabilities'] ?? array()) as $cap => $granted) {
				if ($granted && in_array($cap, self::CRITICAL_CAPS, true)) {
					$out[] = (string) $key;
					break;
				}
			}
		}
		sort($out);

		return $out;
	}

	/**
	 * Konta z uprawnieniem krytycznym: przez rolę albo nadanym wprost (klucz
	 * w `capabilities`, który nie jest nazwą roli, to klasyczna tylna furtka).
	 *
	 * @param array<int, array{user_id: int|string, meta_value: mixed}> $rows
	 * @param array<string, mixed> $roles
	 * @param array<int, string> $critical_roles role z uprawnieniem krytycznym, także administrator
	 *
	 * @return array<int, array{id: int, grants: array<int, string>, direct: bool}>
	 */
	public static function privileged_users(array $rows, array $roles, array $critical_roles): array {
		$out = array();
		foreach ($rows as $row) {
			$caps = is_array($row['meta_value']) ? $row['meta_value'] : @unserialize((string) $row['meta_value'], array('allowed_classes' => false));
			if (!is_array($caps)) {
				continue;
			}
			$grants = array();
			$direct = false;
			foreach ($caps as $key => $granted) {
				if (!$granted) {
					continue;
				}
				$key = (string) $key;
				if (isset($roles[$key])) {
					if (in_array($key, $critical_roles, true)) {
						$grants[] = 'role:'.$key;
					}
				} elseif (in_array($key, self::CRITICAL_CAPS, true)) {
					$grants[] = 'cap:'.$key;
					$direct   = true;
				}
			}
			if (array() !== $grants) {
				sort($grants);
				$out[] = array('id' => (int) $row['user_id'], 'grants' => $grants, 'direct' => $direct);
			}
		}
		usort($out, static function (array $a, array $b): int {
			return $a['id'] <=> $b['id'];
		});

		return $out;
	}

	/**
	 * Hasła aplikacji: każde to stały klucz do REST API z uprawnieniami właściciela.
	 *
	 * @param array<int, array{user_id: int|string, meta_value: mixed}> $rows
	 * @param array<int, int> $privileged_ids
	 *
	 * @return array{count: int, privileged: int, keys: array<int, string>}
	 */
	public static function app_passwords(array $rows, array $privileged_ids): array {
		$keys       = array();
		$privileged = 0;
		foreach ($rows as $row) {
			$list = is_array($row['meta_value']) ? $row['meta_value'] : @unserialize((string) $row['meta_value'], array('allowed_classes' => false));
			if (!is_array($list)) {
				continue;
			}
			foreach ($list as $item) {
				if (!is_array($item)) {
					continue;
				}
				$keys[] = (int) $row['user_id'].':'.(string) ($item['uuid'] ?? '');
				if (in_array((int) $row['user_id'], $privileged_ids, true)) {
					$privileged++;
				}
			}
		}
		sort($keys);

		return array('count' => count($keys), 'privileged' => $privileged, 'keys' => $keys);
	}

	/**
	 * Nazwy zadań cron CYKLICZNYCH. Jednorazowe (publikacja wpisu na jutro, sprzątanie
	 * sesji) pojawiają się i znikają same, więc w odcisku byłyby tylko szumem.
	 *
	 * @param mixed $cron wynik _get_cron_array()
	 *
	 * @return array<int, string>
	 */
	public static function recurring_hooks($cron): array {
		$hooks = array();
		foreach (is_array($cron) ? $cron : array() as $events) {
			foreach (is_array($events) ? $events : array() as $hook => $instances) {
				foreach (is_array($instances) ? $instances : array() as $instance) {
					if (is_array($instance) && !empty($instance['schedule'])) {
						$hooks[(string) $hook] = true;
					}
				}
			}
		}
		$hooks = array_keys($hooks);
		sort($hooks);

		return $hooks;
	}

	/** Odcisk zbioru: sól z sekretu instalacji, więc poza tą stroną nic nie mówi. */
	public static function fingerprint(array $parts): string {
		return substr(hash_hmac('sha256', implode('|', $parts), (string) Calmfox_Watch_Settings::get('secret')), 0, 32);
	}

	/**
	 * Sygnały do sekcji `health` (co 60 s, cache 60 s). Kilka lekkich zapytań do bazy;
	 * czego nie da się odczytać, tego pole nie ma (brak to „nie wiemy”, nie zero).
	 *
	 * @return array<string, mixed>
	 */
	public static function signals(): array {
		global $wpdb;
		if (!isset($wpdb) || !function_exists('wp_roles')) {
			return array();
		}
		$out   = array();
		$roles = (array) wp_roles()->roles;

		$critical = self::privileged_roles($roles);
		if (!in_array('administrator', $critical, true) && isset($roles['administrator'])) {
			$critical[] = 'administrator';
		}
		$users = self::query_privileged($critical);
		if (null !== $users) {
			$parts = array_map(static function (array $user): string {
				return $user['id'].':'.implode(',', $user['grants']);
			}, $users);
			$out['privileged'] = array(
				'count'       => count($users),
				'direct'      => count(array_filter($users, static function (array $user): bool { return $user['direct']; })),
				'fingerprint' => self::fingerprint($parts),
				'roles'       => array_values(array_diff($critical, array('administrator'))),
			);

			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 2000", '_application_passwords'), ARRAY_A);
			if (is_array($rows)) {
				$apps = self::app_passwords($rows, array_column($users, 'id'));
				$out['appPasswords'] = array('count' => $apps['count'], 'privileged' => $apps['privileged'], 'fingerprint' => self::fingerprint($apps['keys']));
			}
		}

		$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix).'%'));
		if (is_array($tables) && array() !== $tables) {
			sort($tables);
			$out['tables'] = array('count' => count($tables), 'fingerprint' => self::fingerprint($tables));
		}

		if (function_exists('_get_cron_array')) {
			$hooks = self::recurring_hooks(_get_cron_array());
			if (array() !== $hooks) {
				$out['cron'] = array('count' => count($hooks), 'fingerprint' => self::fingerprint($hooks));
			}
		}

		return $out;
	}

	/**
	 * Konta z uprawnieniem krytycznym, wyszukane wprost w bazie, z pominięciem
	 * WordPressa: tak też wygląda zmiana zrobiona przez atakującego zapytaniem SQL.
	 *
	 * @param array<int, string> $critical_roles
	 *
	 * @return array<int, array{id: int, grants: array<int, string>, direct: bool}>|null
	 */
	private static function query_privileged(array $critical_roles): ?array {
		global $wpdb;
		$likes  = array();
		$values = array($wpdb->get_blog_prefix().'capabilities');
		foreach (array_merge($critical_roles, self::CRITICAL_CAPS) as $name) {
			$likes[]  = 'meta_value LIKE %s';
			$values[] = '%"'.$wpdb->esc_like($name).'"%';
		}
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND (".implode(' OR ', $likes).') LIMIT 500', $values), ARRAY_A);
		if (!is_array($rows)) {
			return null;
		}

		return self::privileged_users($rows, (array) wp_roles()->roles, $critical_roles);
	}

	/** @return array<string, mixed> */
	public static function privileged_check(array $roles, int $direct): array {
		$label = __('Pełne uprawnienia poza rolą administratora', 'calmfox-watch');
		if (array() === $roles && 0 === $direct) {
			return array('id' => 'privileged_roles', 'status' => 'ok', 'label' => $label,
				'detail' => __('Uprawnienia do instalowania wtyczek i zmiany ustawień ma wyłącznie rola administratora.', 'calmfox-watch'));
		}
		$parts = array();
		if (array() !== $roles) {
			/* translators: %s: nazwy ról */
			$parts[] = sprintf(__('role z takimi uprawnieniami: %s', 'calmfox-watch'), implode(', ', array_slice($roles, 0, 5)));
		}
		if ($direct > 0) {
			/* translators: %d: liczba kont */
			$parts[] = sprintf(__('konta z uprawnieniami nadanymi wprost, z pominięciem roli: %d', 'calmfox-watch'), $direct);
		}

		return array('id' => 'privileged_roles', 'status' => 'warn', 'label' => $label,
			'detail'  => sprintf(
				/* translators: %s: lista */
				__('Instalować wtyczki albo zmieniać ustawienia może nie tylko administrator (%s). Uprawnienia nadane wprost kontu nie są widoczne na liście użytkowników i bywają tylną furtką po włamaniu.', 'calmfox-watch'),
				implode('; ', $parts)),
			'fix'     => __('Sprawdź, która wtyczka dodała te uprawnienia. Rolom spoza listy WordPressa odbierz uprawnienia do wtyczek, motywów i ustawień, a kontom z uprawnieniami nadanymi wprost przywróć zwykłą rolę.', 'calmfox-watch'),
			'command' => 'wp role list --fields=role,name');
	}

	private static function now(): float {
		return null !== self::$clock ? (float) call_user_func(self::$clock) : microtime(true);
	}
}
