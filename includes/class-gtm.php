<?php
/**
 * Google Tag Manager: which containers the site loads and who puts them there (Cookie Dialog, a
 * plugin, the theme), and what a container holds – its tags read from the published gtm.js, matched
 * to the library's services with their cookies.
 *
 * @package Cookie_Dialog
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tag Manager containers.
 */
class Cookie_Dialog_Gtm {

	/** Transient prefix of a container's analysis. */
	const CACHE = 'cookie_dialog_gtm_';

	/**
	 * Tag Manager's own tag templates and the preset they belong to; `__googtag` goes by its ID.
	 */
	const TAGS = array(
		'__gaawc'               => 'ga4',
		'__gaawe'               => 'ga4',
		'__awct'                => 'google-ads',
		'__sp'                  => 'google-ads',
		'__gclidw'              => 'google-ads',
		'__awcc'                => 'google-ads',
		'__awud'                => 'google-ads',
		'__flc'                 => 'google-ads',
		'__fls'                 => 'google-ads',
		'__hjtc'                => 'hotjar',
		'__bzi'                 => 'linkedin-insight',
		'__baut'                => 'microsoft-uet',
		'__pntr'                => 'pinterest-tag',
		'__twitter_website_tag' => 'x-pixel',
	);

	/** Presets Tag Manager's own templates stand for: matched by tag, never by a pattern in the code. */
	const BY_TAG = array( 'ga4', 'google-ads', 'google-tag-manager' );

	/**
	 * A container ID as Tag Manager writes it, or ''.
	 *
	 * @param mixed $id Input.
	 * @return string
	 */
	public static function id( $id ) {
		$id = strtoupper( trim( (string) $id ) );
		return preg_match( '/^GTM-[A-Z0-9]{4,12}$/', $id ) ? $id : '';
	}

	/**
	 * A container's analysis: from the cache, or read from Google when asked for (or not cached).
	 *
	 * @param string $id    Container ID.
	 * @param bool   $fresh Read it again.
	 * @param bool   $fetch Read it when it is not cached (false: only the cache).
	 * @return array|null `id`, `at`, `services`, `other`, `custom`, `tags`, `error`.
	 */
	public static function read( $id, $fresh = false, $fetch = true ) {
		$id = self::id( $id );
		if ( '' === $id ) {
			return null;
		}
		$cached = get_transient( self::CACHE . $id );
		if ( is_array( $cached ) && ! $fresh ) {
			return $cached;
		}
		if ( ! $fetch ) {
			return null;
		}
		$response = wp_remote_get(
			'https://www.googletagmanager.com/gtm.js?id=' . rawurlencode( $id ),
			array( 'timeout' => 15 )
		);
		if ( is_wp_error( $response ) ) {
			$result = self::failed( $id, $response->get_error_message() );
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$result = self::failed( $id, __( 'Tag Manager kennt diesen Container nicht – oder er ist noch nicht veröffentlicht.', 'cookie-dialog' ) );
		} else {
			$result = array( 'id' => $id ) + self::parse( (string) wp_remote_retrieve_body( $response ) );
		}
		$result['at'] = time();
		// A failed read is kept briefly, so a page view does not ask Google again and again.
		set_transient( self::CACHE . $id, $result, $result['error'] ? 10 * MINUTE_IN_SECONDS : DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * An analysis that could not be made.
	 *
	 * @param string $id      Container ID.
	 * @param string $message Why.
	 * @return array
	 */
	private static function failed( $id, $message ) {
		return array(
			'id'       => $id,
			'error'    => $message,
			'services' => array(),
			'other'    => array(),
			'custom'   => 0,
			'tags'     => 0,
		);
	}

	/**
	 * What a published container (gtm.js) holds: its active tags, as services of the library with
	 * their cookies; Universal Analytics and tags nobody knows apart.
	 *
	 * @param string $js The container's gtm.js.
	 * @return array `services` (preset, name, category, ids, tags, cookies), `other`, `custom`, `tags`, `error`.
	 */
	public static function parse( $js ) {
		$out  = array(
			'error'    => '',
			'services' => array(),
			'other'    => array(),
			'custom'   => 0,
			'tags'     => 0,
		);
		$data = null;
		if ( preg_match( '/var data = (\{.*?\})\s*;\s*\n/s', $js, $m ) ) {
			$data = json_decode( $m[1], true );
		}
		if ( ! is_array( $data ) || ! isset( $data['resource']['tags'] ) ) {
			$out['error'] = __( 'Den Container konnte ich nicht lesen.', 'cookie-dialog' );
			return $out;
		}

		$found  = array();
		$add    = static function ( $preset_id, $tag_id = '' ) use ( &$found ) {
			$found[ $preset_id ] = $found[ $preset_id ] ?? array(
				'tags' => 0,
				'ids'  => array(),
			);
			++$found[ $preset_id ]['tags'];
			if ( $tag_id && ! in_array( $tag_id, $found[ $preset_id ]['ids'], true ) ) {
				$found[ $preset_id ]['ids'][] = $tag_id;
			}
		};
		$ua     = 0;
		$custom = array();
		foreach ( (array) $data['resource']['tags'] as $tag ) {
			$fn = (string) ( $tag['function'] ?? '' );
			if ( '' === $fn || '__paused' === $fn ) {
				continue;
			}
			++$out['tags'];
			if ( '__googtag' === $fn ) {
				$tag_id = strtoupper( (string) ( $tag['vtp_tagId'] ?? '' ) );
				if ( str_starts_with( $tag_id, 'G-' ) ) {
					$add( 'ga4', $tag_id );
				} elseif ( str_starts_with( $tag_id, 'AW-' ) || str_starts_with( $tag_id, 'DC-' ) ) {
					$add( 'google-ads', $tag_id );
				} else {
					$custom[] = wp_json_encode( $tag );
				}
			} elseif ( isset( self::TAGS[ $fn ] ) ) {
				$tag_id = '';
				foreach ( array( 'vtp_measurementId', 'vtp_conversionId', 'vtp_tagId' ) as $key ) {
					if ( isset( $tag[ $key ] ) && is_scalar( $tag[ $key ] ) ) {
						$tag_id = (string) $tag[ $key ];
						break;
					}
				}
				if ( '__awct' === $fn && $tag_id && ctype_digit( $tag_id ) ) {
					$tag_id = 'AW-' . $tag_id;
				}
				$add( self::TAGS[ $fn ], $tag_id );
			} elseif ( '__ua' === $fn ) {
				++$ua;
			} elseif ( '__html' === $fn || str_starts_with( $fn, '__cvt_' ) ) {
				$custom[] = isset( $tag['vtp_html'] ) && is_string( $tag['vtp_html'] ) ? $tag['vtp_html'] : wp_json_encode( $tag );
			}
		}

		// Custom HTML and templates: by the library's patterns, in the tag and in the template code.
		$presets = array_filter(
			Cookie_Dialog_Config::library(),
			static fn( $p ) => ! in_array( $p['id'], self::BY_TAG, true ) && in_array( $p['category'] ?? '', array( 'statistics', 'marketing', 'functional' ), true ) && ! empty( $p['patterns'] )
		);
		$code    = str_replace( '\\/', '/', $js );
		$matched = 0;
		foreach ( $custom as $body ) {
			$best = self::best( $presets, $body );
			if ( $best ) {
				$add( $best );
				++$matched;
			}
		}
		$out['custom'] = count( $custom ) - $matched;
		// A template's code sits outside its tag: a pattern in the container counts once.
		foreach ( $presets as $preset ) {
			if ( ! isset( $found[ $preset['id'] ] ) && self::best( array( $preset ), $code ) ) {
				$found[ $preset['id'] ] = array(
					'tags' => 0,
					'ids'  => array(),
				);
				if ( $out['custom'] > 0 ) {
					--$out['custom'];
				}
			}
		}

		foreach ( $found as $preset_id => $entry ) {
			$preset = Cookie_Dialog_Config::preset( $preset_id );
			if ( ! $preset ) {
				continue;
			}
			$out['services'][] = array(
				'preset'   => $preset_id,
				'name'     => $preset['name'],
				'category' => $preset['category'],
				'ids'      => $entry['ids'],
				'tags'     => $entry['tags'],
				'cookies'  => array_values( array_map( static fn( $c ) => is_array( $c ) ? (string) ( $c['name'] ?? '' ) : (string) $c, (array) ( $preset['cookies'] ?? array() ) ) ),
			);
		}
		if ( $ua ) {
			$out['other'][] = array(
				'name' => 'Universal Analytics',
				'tags' => $ua,
				'note' => __( 'Google hat Universal Analytics eingestellt – die Tags messen nichts mehr und können weg.', 'cookie-dialog' ),
			);
		}
		return $out;
	}

	/**
	 * What a container holds, in one line.
	 *
	 * @param array|null $container An analysis.
	 * @return string
	 */
	public static function summary( $container ) {
		if ( ! $container ) {
			return __( 'Noch nicht gelesen.', 'cookie-dialog' );
		}
		if ( $container['error'] ) {
			return $container['error'];
		}
		$parts = array_map(
			static fn( $s ) => $s['ids'] ? $s['name'] . ' (' . implode( ', ', $s['ids'] ) . ')' : $s['name'],
			$container['services']
		);
		foreach ( $container['other'] as $o ) {
			$parts[] = $o['name'];
		}
		if ( $container['custom'] ) {
			/* translators: %d: number of tags */
			$parts[] = sprintf( _n( '%d eigenes Tag', '%d eigene Tags', $container['custom'], 'cookie-dialog' ), $container['custom'] );
		}
		return $parts
			/* translators: %s: what the container holds */
			? sprintf( __( 'Im Container: %s.', 'cookie-dialog' ), implode( ' · ', $parts ) )
			: __( 'Der Container hat keine aktiven Tags.', 'cookie-dialog' );
	}

	/**
	 * The preset whose pattern a piece of code holds.
	 *
	 * @param array  $presets Presets.
	 * @param string $code    Code.
	 * @return string The preset's ID, or ''.
	 */
	private static function best( array $presets, $code ) {
		$best  = '';
		$score = 0;
		foreach ( $presets as $preset ) {
			$s = Cookie_Dialog_Config::score( array( 'strict' => true ) + $preset, $code, '', false );
			if ( $s > $score ) {
				$best  = $preset['id'];
				$score = $s;
			}
		}
		return $best;
	}

	/**
	 * The containers the scanned pages load: by Cookie Dialog (`ours`) or by someone else (`theirs`),
	 * and whether every copy of someone else's waits for consent (`held`).
	 *
	 * @param array $pages URL → page (`body`).
	 * @return array ID → `paths`, `ours`, `theirs`, `held`.
	 */
	public static function found( array $pages ) {
		$found = array();
		foreach ( $pages as $url => $page ) {
			$body = (string) ( $page['body'] ?? '' );
			if ( '' === $body || ! preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $body, $scripts, PREG_SET_ORDER ) ) {
				continue;
			}
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$path = $path ? $path : '/';
			foreach ( $scripts as $script ) {
				$attrs = $script[1];
				// The dialog's own configuration names the container but loads nothing.
				if ( preg_match( '#type=["\']application/(ld\+)?json#i', $attrs ) ) {
					continue;
				}
				if ( ! preg_match_all( '/GTM-[A-Z0-9]{4,12}/', $attrs . $script[2], $ids ) ) {
					continue;
				}
				$held = (bool) preg_match( '#type=["\']text/plain|data-cookie-dialog-held#i', $attrs );
				$ours = (bool) preg_match( '#data-cookie-dialog(-held)?=["\']gtm#i', $attrs );
				foreach ( array_unique( $ids[0] ) as $id ) {
					$entry = $found[ $id ] ?? array(
						'paths'  => array(),
						'ours'   => false,
						'theirs' => false,
						'held'   => true,
					);
					if ( ! in_array( $path, $entry['paths'], true ) ) {
						$entry['paths'][] = $path;
					}
					if ( $ours ) {
						$entry['ours'] = true;
					} else {
						$entry['theirs'] = true;
						$entry['held']   = $entry['held'] && $held;
					}
					$found[ $id ] = $entry;
				}
			}
		}
		return $found;
	}

	/**
	 * Who puts a container on the site besides Cookie Dialog: a plugin's settings, the theme's files
	 * or the Customizer, a post or snippet; else unknown.
	 *
	 * @param string $id Container ID.
	 * @return array `kind` (plugin, theme, post, unknown), `name`, `where`.
	 */
	public static function source( $id ) {
		global $wpdb;
		$id = self::id( $id );
		if ( '' === $id ) {
			return array(
				'kind'  => 'unknown',
				'name'  => '',
				'where' => '',
			);
		}
		$like = '%' . $wpdb->esc_like( $id ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-off search while the site is read.
		$options = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 10",
				$like,
				'cookie\_dialog%',
				'\_%transient%'
			)
		);
		$theme   = wp_get_theme();
		foreach ( (array) $options as $option ) {
			if ( str_starts_with( $option, 'theme_mods_' ) ) {
				return array(
					'kind'  => 'theme',
					'name'  => $theme->get( 'Name' ),
					'where' => __( 'Customizer', 'cookie-dialog' ),
				);
			}
			$plugin = self::plugin_of_option( $option );
			if ( $plugin ) {
				return array(
					'kind'  => 'plugin',
					'name'  => $plugin,
					'where' => $option,
				);
			}
		}
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
			$file = self::file_with( $dir, $id );
			if ( $file ) {
				return array(
					'kind'  => 'theme',
					'name'  => $theme->get( 'Name' ),
					'where' => $file,
				);
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-off search while the site is read.
		$post = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT ID, post_type, post_title FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status IN ('publish','private','draft') AND post_type NOT IN ('revision') LIMIT 1",
				$like
			)
		);
		if ( $post ) {
			$type = get_post_type_object( $post->post_type );
			return array(
				'kind'  => 'post',
				'name'  => $type ? $type->labels->singular_name : $post->post_type,
				'where' => (string) $post->post_title,
			);
		}
		if ( $options ) {
			return array(
				'kind'  => 'plugin',
				'name'  => '',
				'where' => (string) $options[0],
			);
		}
		return array(
			'kind'  => 'unknown',
			'name'  => '',
			'where' => '',
		);
	}

	/**
	 * The active plugin an option belongs to: the library's Tag Manager plugins first, then a plugin
	 * whose folder starts like the option.
	 *
	 * @param string $option Option name.
	 * @return string The plugin's name, or ''.
	 */
	private static function plugin_of_option( $option ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known  = array(
			'gtm4wp'        => 'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php',
			'googlesitekit' => 'google-site-kit/google-site-kit.php',
		);
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$key    = strtolower( preg_replace( '/[^a-z0-9]/i', '', $option ) );
		foreach ( $known as $prefix => $file ) {
			if ( str_starts_with( $key, $prefix ) && in_array( $file, $active, true ) ) {
				return $all[ $file ]['Name'] ?? $file;
			}
		}
		foreach ( $active as $file ) {
			$slug = strtolower( preg_replace( '/[^a-z0-9]/i', '', dirname( $file ) ) );
			if ( strlen( $slug ) >= 4 && '.' !== dirname( $file ) && ( str_starts_with( $key, $slug ) || str_starts_with( $slug, substr( $key, 0, max( 4, strlen( $slug ) ) ) ) ) ) {
				return $all[ $file ]['Name'] ?? $file;
			}
		}
		return '';
	}

	/**
	 * The first file of a folder (PHP, JS, HTML; not vendored code) that holds the text.
	 *
	 * @param string $dir  Folder.
	 * @param string $text Text.
	 * @return string The file, relative to the folder's parent, or ''.
	 */
	private static function file_with( $dir, $text ) {
		if ( ! is_dir( $dir ) ) {
			return '';
		}
		$files = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				static fn( $f ) => ! ( $f->isDir() && in_array( $f->getFilename(), array( 'node_modules', 'vendor', '.git' ), true ) )
			)
		);
		$n     = 0;
		foreach ( $files as $file ) {
			if ( ++$n > 3000 ) {
				break;
			}
			if ( ! preg_match( '/\.(php|js|html?)$/i', $file->getFilename() ) || $file->getSize() > 1048576 ) {
				continue;
			}
			$content = file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local theme file.
			if ( false !== $content && false !== strpos( $content, $text ) ) {
				return basename( $dir ) . '/' . ltrim( substr( $file->getPathname(), strlen( $dir ) ), '/' );
			}
		}
		return '';
	}

	/**
	 * Tag Manager as Start shows it: the container Cookie Dialog loads and those the last scan found,
	 * each with who loads it, whether it waits for consent and what it holds.
	 *
	 * @param array|null $config Configuration.
	 * @param array|null $scan   Scan result.
	 * @return array List of `id`, `ours`, `found`, `theirs`, `held`, `paths`, `source`, `container`, `missing`.
	 */
	public static function state( $config = null, $scan = null ) {
		$config = $config ?? Cookie_Dialog_Config::get();
		$scan   = $scan ?? Cookie_Dialog_Scanner::result();
		$own    = (string) $config['google']['gtm'];
		$found  = (array) ( $scan['gtm'] ?? array() );
		$ids    = array_values( array_unique( array_filter( array_merge( array( $own ), array_keys( $found ) ) ) ) );
		$have   = array();
		foreach ( $config['services'] as $s ) {
			$have[] = $s['id'];
			if ( ! empty( $s['preset'] ) ) {
				$have[] = $s['preset'];
			}
		}
		$list = array();
		foreach ( $ids as $id ) {
			$entry     = $found[ $id ] ?? null;
			$container = self::read( $id, false, false );
			$missing   = array();
			foreach ( (array) ( $container['services'] ?? array() ) as $s ) {
				if ( ! in_array( $s['preset'], $have, true ) ) {
					$missing[] = $s['preset'];
				}
			}
			$list[] = array(
				'id'        => $id,
				'ours'      => $id === $own,
				'found'     => (bool) $entry,
				// Loaded by a plugin or the theme as well (or only): whether every copy waits for consent.
				'theirs'    => ! empty( $entry['theirs'] ),
				'held'      => $entry['held'] ?? true,
				'paths'     => $entry['paths'] ?? array(),
				'source'    => $entry['source'] ?? null,
				'by'        => Cookie_Dialog_Checks::gtm_source( $entry['source'] ?? null ),
				'container' => $container,
				'missing'   => $missing,
			);
		}
		return $list;
	}

	/**
	 * The container's services Cookie Dialog does not have yet, added from the library.
	 *
	 * @param string $id Container ID.
	 * @return array Names of the added services.
	 */
	public static function add_services( $id ) {
		$container = self::read( $id );
		$config    = Cookie_Dialog_Config::get();
		$have      = array();
		foreach ( $config['services'] as $s ) {
			$have[] = $s['id'];
			if ( ! empty( $s['preset'] ) ) {
				$have[] = $s['preset'];
			}
		}
		$added = array();
		foreach ( (array) ( $container['services'] ?? array() ) as $s ) {
			$preset = Cookie_Dialog_Config::preset( $s['preset'] );
			if ( ! $preset || in_array( $s['preset'], $have, true ) ) {
				continue;
			}
			$config['services'][] = Cookie_Dialog_Config::service_from_preset( $preset, null, 'scan' );
			$added[]              = $preset['name'];
		}
		if ( $added ) {
			/* translators: 1: container, 2: services */
			Cookie_Dialog_Config::save( $config, sprintf( __( 'Aus %1$s: %2$s', 'cookie-dialog' ), $id, implode( ', ', $added ) ) );
		}
		return $added;
	}
}
