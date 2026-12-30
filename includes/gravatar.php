<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// The 'get_avatar' filter is registered in functions.php only when the setting is on.

/**
 * Replace Gravatar URLs in the src and srcset attributes of an avatar image.
 *
 * @param string $avatar Avatar markup.
 * @return string
 */
function cwvpsb_gravatar_locally($avatar){
	if ( ! is_string( $avatar ) || false === stripos( $avatar, 'gravatar.com' ) ) {
		return $avatar;
	}

	// WordPress 6.2+ provides its own HTML parser.
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $avatar );
		if ( ! $processor->next_tag( array( 'tag_name' => 'img' ) ) ) {
			return $avatar;
		}

		// Handle srcset first so the larger 2x image is the one that gets cached.
		foreach ( array( 'srcset', 'src' ) as $name ) {
			$value = $processor->get_attribute( $name );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$new_value = ( 'srcset' === $name ) ? cwvpsb_localize_avatar_srcset( $value ) : cwvpsb_localize_avatar_url( $value );
			if ( $new_value !== $value ) {
				$processor->set_attribute( $name, $new_value );
			}
		}

		return $processor->get_updated_html();
	}

	// Fallback for WordPress versions older than 6.2.
	$offset = 0;
	while ( false !== ( $start = strpos( $avatar, '<', $offset ) ) ) {
		if ( '<!--' === substr( $avatar, $start, 4 ) ) {
			$end = strpos( $avatar, '-->', $start + 4 );
			if ( false === $end ) {
				break;
			}
			$offset = $end + 3;
			continue;
		}

		if ( ! preg_match( '/\G<([a-z][^\s\/>]*)/i', $avatar, $tag, 0, $start ) ) {
			$offset = $start + 1;
			continue;
		}

		// Walk every tag so that "<img" text inside another tag's attribute is skipped.
		$parsed = cwvpsb_parse_avatar_attributes( $avatar, $start + strlen( $tag[0] ) );
		if ( false === $parsed ) {
			break;
		}
		$offset = $parsed['end'];

		if ( 'img' !== strtolower( $tag[1] ) ) {
			continue;
		}

		$replacements = array();
		// Handle srcset first so the larger 2x image is the one that gets cached.
		foreach ( array( 'srcset', 'src' ) as $name ) {
			if ( ! isset( $parsed['attributes'][ $name ] ) ) {
				continue;
			}
			$attribute = $parsed['attributes'][ $name ];
			$value     = html_entity_decode( $attribute['value'], ENT_QUOTES, 'UTF-8' );
			$new_value = ( 'srcset' === $name ) ? cwvpsb_localize_avatar_srcset( $value ) : cwvpsb_localize_avatar_url( $value );

			if ( $new_value !== $value ) {
				$replacements[ $attribute['start'] ] = array(
					'length' => $attribute['length'],
					'value'  => "'" . esc_attr( $new_value ) . "'",
				);
			}
		}

		krsort( $replacements );
		foreach ( $replacements as $position => $replacement ) {
			$avatar = substr_replace( $avatar, $replacement['value'], $position, $replacement['length'] );
		}
		break;
	}

	return $avatar;
}

/**
 * Read the attributes of a single HTML tag, one at a time.
 *
 * Each quoted value is consumed whole, so text such as "src=" inside an
 * alt attribute is never treated as an attribute.
 *
 * @param string $html   Markup.
 * @param int    $offset Position right after the tag name.
 * @return array|false Attributes and the position after the tag, or false if malformed.
 */
function cwvpsb_parse_avatar_attributes( $html, $offset ) {
	$length     = strlen( $html );
	$attributes = array();

	while ( $offset < $length ) {
		$offset += strspn( $html, " \t\n\r\f/", $offset );
		if ( $offset >= $length ) {
			return false;
		}
		if ( '>' === $html[ $offset ] ) {
			return array(
				'attributes' => $attributes,
				'end'        => $offset + 1,
			);
		}

		$name_length = strcspn( $html, " \t\n\r\f/>=\"'<", $offset );
		if ( 0 === $name_length ) {
			return false;
		}
		$name    = strtolower( substr( $html, $offset, $name_length ) );
		$offset += $name_length;

		$attribute = array(
			'value'  => '',
			'start'  => $offset,
			'length' => 0,
		);

		$next = $offset + strspn( $html, " \t\n\r\f", $offset );
		if ( $next < $length && '=' === $html[ $next ] ) {
			$offset = $next + 1;
			$offset += strspn( $html, " \t\n\r\f", $offset );
			if ( $offset >= $length ) {
				return false;
			}

			$quote = $html[ $offset ];
			if ( '"' === $quote || "'" === $quote ) {
				$close = strpos( $html, $quote, $offset + 1 );
				if ( false === $close ) {
					return false;
				}
				$attribute = array(
					'value'  => substr( $html, $offset + 1, $close - $offset - 1 ),
					'start'  => $offset,
					'length' => $close - $offset + 1,
				);
			} else {
				$value_length = strcspn( $html, " \t\n\r\f>", $offset );
				if ( 0 === $value_length ) {
					return false;
				}
				$attribute = array(
					'value'  => substr( $html, $offset, $value_length ),
					'start'  => $offset,
					'length' => $value_length,
				);
			}
			$offset += $attribute['length'];
		}

		// Browsers use the first occurrence of a duplicated attribute.
		if ( ! isset( $attributes[ $name ] ) ) {
			$attributes[ $name ] = $attribute;
		}
	}

	return false;
}

/**
 * Get the local URL for an avatar URL.
 *
 * @param string $url Decoded avatar URL.
 * @return string Local URL, or the given URL when it is not localized.
 */
function cwvpsb_localize_avatar_url( $url ) {
	if ( ! CWVPSB_Local_Gravatars::parse_gravatar_url( $url ) ) {
		return $url;
	}

	$local_gravatars = new CWVPSB_Local_Gravatars( $url );
	$local_url       = $local_gravatars->get_gravatar();

	if ( $local_url === $url ) {
		return $url;
	}
	return esc_url_raw( (string) $local_url );
}

/**
 * Localize each candidate URL in a srcset value, keeping its descriptor.
 *
 * @param string $srcset Decoded srcset value.
 * @return string
 */
function cwvpsb_localize_avatar_srcset( $srcset ) {
	$candidates = array();
	$changed    = false;
	$length     = strlen( $srcset );
	$offset     = 0;

	while ( $offset < $length ) {
		$offset += strspn( $srcset, " \t\n\r\f,", $offset );
		if ( $offset >= $length ) {
			break;
		}

		$url_length = strcspn( $srcset, " \t\n\r\f", $offset );
		$url        = substr( $srcset, $offset, $url_length );
		$offset    += $url_length;
		$descriptor = '';

		if ( ',' === substr( $url, -1 ) ) {
			$url = rtrim( $url, ',' );
		} else {
			$descriptor_length = strcspn( $srcset, ',', $offset );
			$descriptor        = trim( substr( $srcset, $offset, $descriptor_length ) );
			$offset           += $descriptor_length;
		}

		$local_url = cwvpsb_localize_avatar_url( $url );
		if ( $local_url !== $url ) {
			$changed = true;
		}
		$candidates[] = trim( $local_url . ' ' . $descriptor );
	}

	return $changed ? implode( ', ', $candidates ) : $srcset;
}

/**
 * Remove, once, the avatar files cached before downloads were validated.
 */
function cwvpsb_purge_legacy_gravatars() {
	if ( wp_installing() || get_site_option( 'cwvpsb_gravatars_purged' ) ) {
		return;
	}

	$local_gravatars = new CWVPSB_Local_Gravatars( '', false );
	if ( $local_gravatars->purge_legacy_files() ) {
		update_site_option( 'cwvpsb_gravatars_purged', 1 );
	}
}

class CWVPSB_Local_Gravatars {

	protected $remote_url;
	protected $base_path;
	protected $subfolder_name;
	protected $base_url;
	protected $gravatars_folder;

	const CLEANUP_FREQUENCY = 'weekly';
	const MAX_PROCESS_TIME = 5;
	const DOWNLOAD_TIMEOUT = 5;
	const MAX_FILE_SIZE = 2097152; // 2 MB.
	const MAX_REDIRECTS = 2;

	// Allowed image types (IMAGETYPE_* => extension). 18 is IMAGETYPE_WEBP.
	private static $image_types = array(
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_PNG  => 'png',
		IMAGETYPE_GIF  => 'gif',
		18             => 'webp',
	);

	private static $start_time;
	private static $has_stopped = false;
	private static $failed = array();
	private static $protected = array();
	public function __construct( $url = '', $schedule = true ) {
		$this->remote_url = $url;

		if ( ! $schedule ) {
			return;
		}

		// Add a cleanup routine.
		$this->schedule_cleanup();
		add_action( 'delete_gravatars_folder', array( $this, 'delete_gravatars_folder' ) );
	}

	/**
	 * Validate a Gravatar URL and rebuild it from its checked parts.
	 *
	 * The anchored pattern only accepts known Gravatar hosts, no credentials
	 * or ports, and an /avatar/ path with an MD5, SHA-256 or empty hash.
	 *
	 * @param string $url URL to check.
	 * @return array|false Array with 'url' and 'key', or false if not allowed.
	 */
	public static function parse_gravatar_url( $url ) {
		if ( ! is_string( $url ) ) {
			return false;
		}

		$pattern = '~^(?:https?:)?//((?:(?:www|secure|[0-2])\.)?gravatar\.com)/avatar/([a-f0-9]{64}|[a-f0-9]{32})?(?:\?([^\x00-\x20\x7f"\'<>\\\\`#]*))?\z~i';
		if ( ! preg_match( $pattern, $url, $matches ) ) {
			return false;
		}

		$hash  = isset( $matches[2] ) ? strtolower( $matches[2] ) : '';
		$query = isset( $matches[3] ) ? $matches[3] : '';

		return array(
			'url' => 'https://' . strtolower( $matches[1] ) . '/avatar/' . $hash . ( '' !== $query ? '?' . $query : '' ),
			'key' => '' !== $hash ? $hash : 'default',
		);
	}

	public function get_gravatar() {

		// Leave anything that is not a Gravatar URL untouched.
		$gravatar = self::parse_gravatar_url( $this->remote_url );
		if ( ! $gravatar ) {
			return $this->remote_url;
		}

		// Early exit if we don't want to process.
		if ( ! $this->should_process() || isset( self::$failed[ $gravatar['key'] ] ) ) {
			return $this->get_fallback_url();
		}

		$filesystem = $this->get_filesystem();
		if ( ! $filesystem ) {
			return $this->get_fallback_url();
		}

		cwvpsb_purge_legacy_gravatars();

		$base_path = $this->get_base_path();

		// If the gravatars folder doesn't exist, create it.
		if ( ! file_exists( $base_path ) && ! $filesystem->mkdir( $base_path, FS_CHMOD_DIR ) && ! file_exists( $base_path ) ) {
			return $this->get_fallback_url();
		}

		$this->protect_folder( $base_path );

		// Check if the file already exists.
		foreach ( self::$image_types as $extension ) {
			$filename = $gravatar['key'] . '.' . $extension;
			if ( file_exists( $base_path . '/' . $filename ) ) {
				return $this->get_base_url() . '/' . $filename;
			}
		}

		$body      = $this->download_image( $gravatar['url'] );
		$extension = ( false !== $body ) ? $this->get_image_extension( $body ) : false;

		if ( $extension ) {
			$filename = $gravatar['key'] . '.' . $extension;
			if ( $filesystem->put_contents( $base_path . '/' . $filename, $body, FS_CHMOD_FILE ) ) {
				return $this->get_base_url() . '/' . $filename;
			}
			$filesystem->delete( $base_path . '/' . $filename );
		}

		self::$failed[ $gravatar['key'] ] = true;
		return $this->get_fallback_url();
	}

	/**
	 * Add an index file and Apache rules that allow only image files to be served.
	 *
	 * Skipped for custom folders set through a filter, which may hold other files.
	 *
	 * @param string $base_path Gravatars folder path.
	 */
	protected function protect_folder( $base_path ) {
		if ( isset( self::$protected[ $base_path ] ) ) {
			return;
		}
		self::$protected[ $base_path ] = true;

		$filesystem = $this->get_filesystem();
		if ( $filesystem->wp_content_dir() . '/gravatars' !== $base_path ) {
			return;
		}

		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "# Serve only cached avatar images.\n"
				. "<FilesMatch \"^(?!.*\\.(jpg|png|gif|webp)$)\">\n"
				. "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
				. "</FilesMatch>\n",
		);

		foreach ( $files as $name => $contents ) {
			if ( ! $filesystem->exists( $base_path . '/' . $name ) ) {
				$filesystem->put_contents( $base_path . '/' . $name, $contents, FS_CHMOD_FILE );
			}
		}
	}

	/**
	 * Download an avatar, following redirects only to trusted hosts.
	 *
	 * @param string $url Validated Gravatar URL.
	 * @return string|false Response body, or false on failure.
	 */
	protected function download_image( $url ) {
		$args = array(
			'timeout'             => self::DOWNLOAD_TIMEOUT,
			'redirection'         => 0,
			// One extra byte lets us detect a truncated response.
			'limit_response_size' => self::MAX_FILE_SIZE + 1,
		);

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$response = wp_safe_remote_get( $url, $args );
			if ( is_wp_error( $response ) ) {
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				$body = wp_remote_retrieve_body( $response );
				if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAX_FILE_SIZE ) {
					return false;
				}
				return $body;
			}

			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				return false;
			}

			$url = $this->get_redirect_url( wp_remote_retrieve_header( $response, 'location' ), $url );
			if ( ! $url ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * Validate a redirect target.
	 *
	 * Gravatar serves custom default images through the i0-i3.wp.com CDN.
	 *
	 * @param string $location Location header.
	 * @param string $current  URL that returned the redirect.
	 * @return string|false
	 */
	protected function get_redirect_url( $location, $current ) {
		if ( ! is_string( $location ) || '' === $location ) {
			return false;
		}

		if ( '/' === $location[0] && ( ! isset( $location[1] ) || '/' !== $location[1] ) ) {
			$location = 'https://' . wp_parse_url( $current, PHP_URL_HOST ) . $location;
		}

		$gravatar = self::parse_gravatar_url( $location );
		if ( $gravatar ) {
			return $gravatar['url'];
		}

		if ( preg_match( '~^https://i[0-3]\.wp\.com/[^\x00-\x20\x7f"\'<>\\\\`#]*\z~i', $location ) ) {
			return $location;
		}

		return false;
	}

	/**
	 * Detect the image type from the file contents.
	 *
	 * @param string $body Downloaded bytes.
	 * @return string|false File extension, or false if not an allowed image.
	 */
	protected function get_image_extension( $body ) {
		$info = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid data is expected here.
		if ( empty( $info[0] ) || empty( $info[1] ) || ! isset( $info[2], self::$image_types[ $info[2] ] ) ) {
			return false;
		}
		return self::$image_types[ $info[2] ];
	}

	/**
	 * Delete previously cached avatars and the cached pages that reference them.
	 *
	 * @return bool True when done, false to retry later.
	 */
	public function purge_legacy_files() {
		$filesystem = $this->get_filesystem();
		if ( ! $filesystem ) {
			return false;
		}

		if ( ! $filesystem->is_dir( $this->get_base_path() ) ) {
			return true;
		}

		if ( ! $this->delete_gravatars_folder() ) {
			return false;
		}

		if ( class_exists( 'CWVPSB_Cache' ) ) {
			CWVPSB_Cache::clear_total_cache();
		}

		return true;
	}

	public function get_base_path() {
		if ( ! $this->base_path ) {
			$this->base_path = apply_filters(
				'cwvpsb_get_local_gravatars_base_path',
				$this->get_filesystem()->wp_content_dir() . '/gravatars'
			);
		}
		return $this->base_path;
	}

	public function get_base_url() {
		if ( ! $this->base_url ) {
			$this->base_url = apply_filters(
				'cwvpsb_get_local_gravatars_base_url',
				content_url() . '/gravatars'
			);
		}
		return $this->base_url;
	}

	public function schedule_cleanup() {
		if ( ! is_multisite() || ( is_multisite() && is_main_site() ) ) {
			if ( ! wp_next_scheduled( 'delete_gravatars_folder' ) && ! wp_installing() ) {
				wp_schedule_event(
					time(),
					apply_filters( 'cwvpsb_get_local_gravatars_cleanup_frequency', self::CLEANUP_FREQUENCY ),
					'delete_gravatars_folder'
				);
			}
		}
	}

	public function delete_gravatars_folder() {
		return $this->get_filesystem()->delete( $this->get_base_path(), true );
	}

	protected function get_filesystem() {
		global $wp_filesystem;

		// If the filesystem has not been instantiated yet, do it here.
		if ( ! $wp_filesystem ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once wp_normalize_path( ABSPATH . '/wp-admin/includes/file.php' );
			}
			\WP_Filesystem();
		}
		return $wp_filesystem;
	}

	public function should_process() {

		// Early exit if we've already determined we want to stop.
		if ( self::$has_stopped ) {
			return false;
		}

		// Set the start time.
		if ( ! self::$start_time ) {
			self::$start_time = time();
		}

		// Return false if we've got over the max time limit.
		if ( time() > self::$start_time + $this->get_max_process_time() ) {
			self::$has_stopped = true;
			return false;
		}

		// Falback to true.
		return true;
	}

	public function get_max_process_time() {
		return apply_filters( 'cwvpsb_get_local_gravatars_max_process_time', self::MAX_PROCESS_TIME );
	}

	public function get_fallback_url() {
		return apply_filters( 'cwvpsb_get_local_gravatars_fallback_url', $this->remote_url, $this->remote_url );
	}
}
