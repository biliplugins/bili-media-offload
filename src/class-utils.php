<?php
/**
 * Shared helpers: settings, permission checks, stored data, background queues and signed storage requests.
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers.
 */
class Utils {

	/**
	 * Capability needed for settings and library-wide actions.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Option holding every plugin setting.
	 */
	const OPTION_KEY = 'bilimo_settings';

	/**
	 * Option holding the secret the queue's loopback request must send.
	 */
	const QUEUE_TOKEN_OPTION = 'bilimo_queue_token';

	/**
	 * Every setting with its default value, in stored order.
	 *
	 * @var array<string, mixed>
	 */
	const DEFAULTS = array(
		'offload'         => false,
		'offload_setting' => array(),
	);

	/*
	 * Settings.
	 */

	/**
	 * All settings: the stored values over DEFAULTS.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$settings = get_option( self::OPTION_KEY, array() );

		return array_merge( self::DEFAULTS, is_array( $settings ) ? $settings : array() );
	}

	/**
	 * Save one setting.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Setting value.
	 * @return void
	 */
	public static function update_setting( string $key, $value ): void {
		update_option( self::OPTION_KEY, array_merge( self::get_settings(), array( $key => $value ) ) );
	}

	/**
	 * The offload_setting array: the selected `service` and every provider's fields.
	 *
	 * @return array
	 */
	public static function get_offload_setting(): array {
		$setting = self::get_settings()['offload_setting'];

		return is_array( $setting ) ? $setting : array();
	}

	/**
	 * One offload_setting field as a trimmed string.
	 *
	 * @param string $field Field name.
	 * @return string '' when unset.
	 */
	public static function get_setting_field( string $field ): string {
		$value = self::get_offload_setting()[ $field ] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Merge fields into the offload_setting array.
	 *
	 * @param array<string, mixed> $fields Field => value.
	 * @return void
	 */
	public static function update_setting_fields( array $fields ): void {
		self::update_setting( 'offload_setting', array_merge( self::get_offload_setting(), $fields ) );
	}

	/*
	 * Permissions.
	 */

	/**
	 * REST permission check for settings and library-wide actions.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_permission() {
		if ( current_user_can( self::CAPABILITY ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'You do not have permission to perform this action.', 'bili-media-offload' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/*
	 * Stored data.
	 */

	/**
	 * Unserialize stored data without creating objects.
	 *
	 * @param string $data Serialized data.
	 * @return mixed Null when the data is broken or holds an object, so it can't be saved back safely.
	 */
	public static function unserialize_data( string $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Reads WordPress's own meta format; objects are never created, and broken data returns false.
		$value = @unserialize( trim( $data ), array( 'allowed_classes' => false ) );

		return false === $value || self::has_object( $value ) ? null : $value;
	}

	/**
	 * Whether a value is or contains an object.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function has_object( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_object( $item ) ) {
					return true;
				}
			}
			return false;
		}

		return is_object( $value );
	}

	/*
	 * Background queues, one Action Scheduler group each.
	 */

	/**
	 * Register a queue's loopback handler.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function register_queue( string $group ): void {
		// The loopback request carries no cookies, so only the logged-out hook is needed.
		add_action(
			'wp_ajax_nopriv_bilimo_run_queue_' . $group,
			static function () use ( $group ) {
				self::run_queue( $group );
			}
		);
	}

	/**
	 * Run Action Scheduler from the loopback request, then chain another one while work is left.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	private static function run_queue( string $group ): void {
		$token = isset( $_SERVER['HTTP_X_BILIMO_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_BILIMO_TOKEN'] ) ) : '';
		if ( ! hash_equals( self::get_queue_token(), $token ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}

		$processed = \ActionScheduler::runner()->run( $group );

		// Chain only after progress: when another runner holds the queue, that runner continues instead.
		if ( $processed > 0 && self::count_tasks( $group, \ActionScheduler_Store::STATUS_PENDING ) > 0 ) {
			self::start_queue( $group );
		}

		wp_die( 'OK' );
	}

	/**
	 * Start processing a queue now, without waiting for WP-Cron.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function start_queue( string $group ): void {
		// POST, so no cache layer answers the loopback instead of WordPress.
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests.
				'headers'   => array( 'X-Bilimo-Token' => self::get_queue_token() ),
				'body'      => array( 'action' => 'bilimo_run_queue_' . $group ),
			)
		);
	}

	/**
	 * The secret loopback requests must send, created on first use.
	 *
	 * @return string
	 */
	private static function get_queue_token(): string {
		$token = (string) get_option( self::QUEUE_TOKEN_OPTION, '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 64, false );
			update_option( self::QUEUE_TOKEN_OPTION, $token, false );
		}

		return $token;
	}

	/**
	 * Add a task to a queue; a task already waiting only gets the new priority.
	 *
	 * @param string $group    Action Scheduler group.
	 * @param string $hook     Worker hook.
	 * @param array  $args     Worker arguments.
	 * @param int    $priority Lower runs first.
	 * @return int Action ID.
	 */
	public static function add_to_queue( string $group, string $hook, array $args, int $priority = 20 ): int {
		global $wpdb;

		$action_id = \ActionScheduler::store()->query_action(
			array(
				'group'  => $group,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
				'args'   => $args,
			)
		);
		if ( $action_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Action Scheduler has no API to change a waiting action's priority.
			$wpdb->update( $wpdb->actionscheduler_actions, array( 'priority' => $priority ), array( 'action_id' => $action_id ) );

			return (int) $action_id;
		}

		return as_enqueue_async_action( $hook, $args, $group, false, $priority );
	}

	/**
	 * Number of a queue's tasks with a status.
	 *
	 * @param string $group  Action Scheduler group.
	 * @param string $status One of ActionScheduler_Store's statuses.
	 * @return int
	 */
	public static function count_tasks( string $group, string $status ): int {
		return (int) \ActionScheduler::store()->query_actions(
			array(
				'group'  => $group,
				'status' => $status,
			),
			'count'
		);
	}

	/**
	 * Number of a queue's tasks waiting or running.
	 *
	 * @param string $group Action Scheduler group.
	 * @return int
	 */
	public static function get_in_queue_count( string $group ): int {
		return self::count_tasks( $group, \ActionScheduler_Store::STATUS_PENDING ) + self::count_tasks( $group, \ActionScheduler_Store::STATUS_RUNNING );
	}

	/**
	 * Cancel every waiting task of a queue.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function clear_queue( string $group ): void {
		as_unschedule_all_actions( '', array(), $group );
	}

	/*
	 * Storage API requests (AWS Signature Version 4), shared by every provider. Each takes the provider class first.
	 */

	/**
	 * Storage API error codes for rejected credentials.
	 *
	 * @var string[]
	 */
	const INVALID_CREDENTIAL_CODES = array( 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'ExpiredToken' );

	/**
	 * Whether a provider's current credentials already connected (and weren't rejected since).
	 *
	 * @param string $provider Provider class.
	 * @return bool
	 */
	public static function is_connection_verified( string $provider ): bool {
		$credentials = $provider::get_credentials();

		return null !== $credentials && hash_equals( self::get_setting_field( $provider::SETTING_VERIFIED_CREDENTIALS ), self::get_credentials_fingerprint( $credentials ) );
	}

	/**
	 * Forget that a provider's credentials connected, so the admin page tests them again.
	 *
	 * @param string $provider Provider class.
	 * @return void
	 */
	public static function forget_verified_credentials( string $provider ): void {
		if ( '' !== self::get_setting_field( $provider::SETTING_VERIFIED_CREDENTIALS ) ) {
			self::update_setting_fields( array( $provider::SETTING_VERIFIED_CREDENTIALS => '' ) );
		}
	}

	/**
	 * Verify a provider's credentials with ListBuckets; skipped when they already connected.
	 *
	 * @param string $provider Provider class.
	 * @return array{success: bool}|\WP_Error
	 */
	public static function test_connection( string $provider ) {
		if ( ! self::is_connection_verified( $provider ) ) {
			$xml = self::parse_xml( $provider, self::signed_request( $provider, 'GET', '/', array(), '', $provider::DEFAULT_REGION ) );
			if ( is_wp_error( $xml ) ) {
				return $xml;
			}
			self::remember_verified_credentials( $provider );
		}

		return array( 'success' => true );
	}

	/**
	 * List the buckets the provider's credentials can access.
	 *
	 * @param string                $provider Provider class.
	 * @param array<string, string> $query    ListBuckets query parameters.
	 * @return array<int, array{name: string, region: string}>|\WP_Error
	 */
	public static function list_buckets( string $provider, array $query = array() ) {
		$xml = self::parse_xml( $provider, self::signed_request( $provider, 'GET', '/', $query, '', $provider::DEFAULT_REGION ) );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		self::remember_verified_credentials( $provider );

		$buckets      = array();
		$bucket_nodes = isset( $xml->Buckets->Bucket ) ? $xml->Buckets->Bucket : array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML tag names are case-sensitive.
		foreach ( $bucket_nodes as $bucket_node ) {
			$name = trim( (string) $bucket_node->Name ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML tag name.
			if ( '' === $name ) {
				continue;
			}
			$region = trim( (string) $bucket_node->BucketRegion ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML tag name.
			$region = '' !== $region ? $region : $provider::get_bucket_region( $name );
			if ( is_wp_error( $region ) ) {
				return $region;
			}
			$buckets[] = array(
				'name'   => $name,
				'region' => $region,
			);
		}

		return $buckets;
	}

	/**
	 * Create a bucket in one of the provider's regions.
	 *
	 * @param string $provider Provider class.
	 * @param string $bucket   Bucket name.
	 * @param string $region   Region slug.
	 * @return array{success: bool, bucket: string, region: string}|\WP_Error
	 */
	public static function create_bucket( string $provider, string $bucket, string $region ) {
		$bucket = trim( $bucket );
		$region = trim( $region );
		if ( '' === $bucket || '' === $region ) {
			return new \WP_Error( 'InvalidParameter', 'Bucket name and region are required.' );
		}
		if ( ! isset( Offload::get_regions( $provider )[ $region ] ) ) {
			return new \WP_Error( 'InvalidParameter', 'Choose a region from the list.' );
		}

		$body    = '';
		$headers = array();
		if ( $provider::DEFAULT_REGION !== $region ) {
			$body = sprintf(
				// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- XML namespace of an S3 API request, not a loaded file.
				'<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>%s</LocationConstraint></CreateBucketConfiguration>',
				esc_xml( $region )
			);
			$headers['content-type'] = 'application/xml';
		}
		$response = self::signed_request( $provider, 'PUT', '/' . rawurlencode( $bucket ), array(), $body, $region, $headers );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'success' => true,
			'bucket'  => $bucket,
			'region'  => $region,
		);
	}

	/**
	 * Upload local files to one bucket in parallel, in batches that fit the PHP memory limit.
	 *
	 * @param string $provider Provider class.
	 * @param string $bucket   Bucket name.
	 * @param array  $files    Per file: `key` (object key), `path` (local path), `type` (content type).
	 * @param string $region   Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null> Per file: null when stored, else the error.
	 */
	public static function put_objects( string $provider, string $bucket, array $files, string $region = '' ): array {
		wp_raise_memory_limit( 'admin' );
		$results = array();
		$batch   = array();
		$size    = 0;
		foreach ( $files as $index => $file ) {
			$file_size = is_readable( $file['path'] ) ? (int) filesize( $file['path'] ) : 0;
			if ( ! empty( $batch ) && ! self::fits_in_memory( $size + $file_size ) ) {
				$results += self::send_parallel( $provider, 'PUT', $bucket, $batch, $region );
				$batch    = array();
				$size     = 0;
			}
			$batch[ $index ] = $file;
			$size           += $file_size;
		}

		return empty( $batch ) ? $results : $results + self::send_parallel( $provider, 'PUT', $bucket, $batch, $region );
	}

	/**
	 * Download objects to local files in parallel, each through a temporary file in its directory.
	 *
	 * @param string $provider Provider class.
	 * @param string $bucket   Bucket name.
	 * @param array  $files    Per file: `key` (object key), `path` (local destination).
	 * @param string $region   Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null> Per file: null when saved, else the error.
	 */
	public static function download_objects( string $provider, string $bucket, array $files, string $region = '' ): array {
		$results = array();
		foreach ( $files as $index => $file ) {
			$directory = dirname( $file['path'] );
			$temp_file = is_dir( $directory ) && wp_is_writable( $directory ) ? tempnam( $directory, '.bilimo-' ) : false;
			if ( false === $temp_file ) {
				$results[ $index ] = new \WP_Error( 'LocalDirectoryNotWritable', 'The local media directory is not writable.' );
				unset( $files[ $index ] );
				continue;
			}
			$files[ $index ]['filename'] = $temp_file;
		}
		if ( empty( $files ) ) {
			return $results;
		}
		// A fatal error mid-download must not leave temp files behind.
		$temp_files = wp_list_pluck( $files, 'filename' );
		register_shutdown_function(
			static function () use ( $temp_files ) {
				array_map( 'wp_delete_file', array_filter( $temp_files, 'is_file' ) );
			}
		);

		foreach ( self::send_parallel( $provider, 'GET', $bucket, $files, $region ) as $index => $error ) {
			$temp_file = $files[ $index ]['filename'];
			// rename() within the same directory is atomic; WP_Filesystem::move() would need filesystem credentials.
			if ( null === $error && ! rename( $temp_file, $files[ $index ]['path'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$error = new \WP_Error( 'LocalFileWriteError', 'The downloaded media file could not be saved locally.' );
			}
			if ( null !== $error ) {
				wp_delete_file( $temp_file );
			}
			$results[ $index ] = $error;
		}

		return $results;
	}

	/**
	 * Delete objects in parallel.
	 *
	 * @param string   $provider Provider class.
	 * @param string   $bucket   Bucket name.
	 * @param string[] $keys     Object keys.
	 * @param string   $region   Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null> Per key: null when deleted, else the error.
	 */
	public static function delete_objects( string $provider, string $bucket, array $keys, string $region = '' ): array {
		$files = array_map(
			static function ( $key ) {
				return array( 'key' => $key );
			},
			$keys
		);

		return self::send_parallel( $provider, 'DELETE', $bucket, $files, $region );
	}

	/**
	 * Whether an object exists in a bucket.
	 *
	 * @param string $provider Provider class.
	 * @param string $bucket   Bucket name.
	 * @param string $key      Object key.
	 * @param string $region   Region; '' looks it up.
	 * @return bool|\WP_Error False when the bucket doesn't have it.
	 */
	public static function head_object( string $provider, string $bucket, string $key, string $region = '' ) {
		$region   = self::request_region( $provider, $bucket, $region );
		$response = is_wp_error( $region ) ? $region : self::signed_request( $provider, 'HEAD', self::object_uri( $bucket, $key ), array(), '', $region );
		if ( is_wp_error( $response ) ) {
			// S3 answers 403 instead of 404 when the key lacks s3:ListBucket.
			return in_array( $response->get_error_code(), array( 'Http404', 'Http403' ), true ) ? false : $response;
		}

		return true;
	}

	/**
	 * Send one SigV4-signed storage API request and return its body.
	 *
	 * @param string                $provider Provider class.
	 * @param string                $method   HTTP method.
	 * @param string                $uri      Canonical URI path.
	 * @param array<string, string> $query    Query parameters.
	 * @param string                $body     Request body.
	 * @param string                $region   Signing region.
	 * @param array<string, string> $headers  Additional headers.
	 * @return string|\WP_Error Response body.
	 */
	public static function signed_request( string $provider, string $method, string $uri, array $query, string $body, string $region, array $headers = array() ) {
		$credentials = $provider::get_credentials();
		if ( null === $credentials ) {
			return new \WP_Error( 'MissingCredentials', sprintf( '%s credentials are not configured.', $provider::get_name() ) );
		}

		$host     = $provider::get_host( $region );
		$headers  = self::sign( $method, $uri, $query, array_merge( array( 'host' => $host ), $headers ), $body, $region, $credentials );
		$response = wp_remote_request(
			'https://' . $host . $uri . self::query_string( $query ),
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'HttpError', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return self::get_response_error( $provider, (string) wp_remote_retrieve_body( $response ), $status );
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Parse a successful storage API XML response.
	 *
	 * @param string           $provider Provider class.
	 * @param string|\WP_Error $body XML body; an error is returned as it is.
	 * @return \SimpleXMLElement|\WP_Error
	 */
	public static function parse_xml( string $provider, $body ) {
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $xml ) {
			/* translators: %s: offload provider name. */
			return new \WP_Error( 'InvalidXml', sprintf( __( '%s returned an invalid XML response.', 'bili-media-offload' ), $provider::get_name() ) );
		}

		return $xml;
	}

	/**
	 * Path of a bucket object, keeping key separators.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $key    Object key.
	 * @return string
	 */
	public static function object_uri( string $bucket, string $key ): string {
		return self::canonical_uri( '/' . trim( $bucket, '/' ) . '/' . ltrim( $key, '/' ) );
	}

	/**
	 * Encode a URI path while keeping its separators.
	 *
	 * @param string $uri URI path.
	 * @return string
	 */
	public static function canonical_uri( string $uri ): string {
		return '/' . ltrim( str_replace( '%2F', '/', rawurlencode( ltrim( $uri, '/' ) ) ), '/' );
	}

	/**
	 * Record that a provider's current credentials work.
	 *
	 * @param string $provider Provider class.
	 * @return void
	 */
	private static function remember_verified_credentials( string $provider ): void {
		$credentials = $provider::get_credentials();
		if ( null !== $credentials && ! self::is_connection_verified( $provider ) ) {
			self::update_setting_fields( array( $provider::SETTING_VERIFIED_CREDENTIALS => self::get_credentials_fingerprint( $credentials ) ) );
		}
	}

	/**
	 * Keyed hash of credentials; never the keys themselves.
	 *
	 * @param array{access_key_id: string, secret_access_key: string} $credentials Credentials.
	 * @return string
	 */
	private static function get_credentials_fingerprint( array $credentials ): string {
		return wp_hash( $credentials['access_key_id'] . "\n" . $credentials['secret_access_key'] );
	}

	/**
	 * The region to sign with: the given one, the selected bucket's, else looked up.
	 *
	 * @param string $provider Provider class.
	 * @param string $bucket   Bucket name.
	 * @param string $region   Region, or ''.
	 * @return string|\WP_Error
	 */
	private static function request_region( string $provider, string $bucket, string $region ) {
		if ( '' !== $region ) {
			return $region;
		}
		$selected = $provider::get_request_location( $provider::get_service_data() );

		return $selected['bucket'] === $bucket && '' !== $selected['region'] ? $selected['region'] : $provider::get_bucket_region( $bucket );
	}

	/**
	 * Send signed object requests at once and wait for every answer.
	 *
	 * @param string $provider Provider class.
	 * @param string $method   HTTP method: PUT (reads `path`, `type`), GET (streams to `filename`) or DELETE.
	 * @param string $bucket   Bucket name.
	 * @param array  $files    Per file: `key`, plus the fields the method uses.
	 * @param string $region   Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null>
	 */
	private static function send_parallel( string $provider, string $method, string $bucket, array $files, string $region ): array {
		$credentials = $provider::get_credentials();
		if ( null === $credentials ) {
			return array_fill_keys( array_keys( $files ), new \WP_Error( 'MissingCredentials', sprintf( '%s credentials are not configured.', $provider::get_name() ) ) );
		}

		$region = self::request_region( $provider, $bucket, $region );
		if ( is_wp_error( $region ) ) {
			return array_fill_keys( array_keys( $files ), $region );
		}

		$host     = $provider::get_host( $region );
		$results  = array();
		$requests = array();
		foreach ( $files as $index => $file ) {
			$body = 'PUT' === $method ? self::read_file( $file['path'] ) : '';
			if ( is_wp_error( $body ) ) {
				$results[ $index ] = $body;
				continue;
			}
			$uri     = self::object_uri( $bucket, $file['key'] );
			$headers = array( 'host' => $host );
			if ( 'PUT' === $method ) {
				$headers['content-type'] = $file['type'];
			}

			$requests[ $index ] = array(
				'url'     => 'https://' . $host . $uri,
				'type'    => $method,
				'headers' => self::sign( $method, $uri, array(), $headers, $body, $region, $credentials ),
				'data'    => $body,
				'options' => isset( $file['filename'] ) ? array( 'filename' => $file['filename'] ) : array(),
			);
		}
		if ( empty( $requests ) ) {
			return $results;
		}

		$options = array(
			'timeout' => 'DELETE' === $method ? 30 : 300,
			'verify'  => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
		);
		// Requests is called directly (WordPress has no parallel wrapper), so apply the WP_PROXY_* settings here.
		$proxy = new \WP_HTTP_Proxy();
		if ( $proxy->is_enabled() && $proxy->send_through_proxy( 'https://' . $host ) ) {
			$address          = $proxy->host() . ':' . $proxy->port();
			$options['proxy'] = $proxy->use_authentication() ? array( $address, $proxy->username(), $proxy->password() ) : $address;
		}

		$requests_class = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : '\Requests';
		foreach ( $requests_class::request_multiple( $requests, $options ) as $index => $response ) {
			$results[ $index ] = self::response_error( $provider, $response, $files[ $index ]['filename'] ?? '' );
		}

		return $results;
	}

	/**
	 * Read a local file for upload.
	 *
	 * @param string $path Local path.
	 * @return string|\WP_Error File contents.
	 */
	private static function read_file( string $path ) {
		if ( ! is_readable( $path ) ) {
			return new \WP_Error( 'LocalFileNotReadable', 'The local media file cannot be read.' );
		}
		if ( ! self::fits_in_memory( (int) filesize( $path ) ) ) {
			return new \WP_Error( 'FileTooLarge', 'The media file is too large to upload within the PHP memory limit.' );
		}

		$body = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Uploads need the local binary payload.
		if ( false === $body ) {
			return new \WP_Error( 'LocalFileReadError', 'The local media file could not be read.' );
		}

		return $body;
	}

	/**
	 * Whether a file of this size can be read and sent within the PHP memory limit.
	 *
	 * @param int $size File size in bytes.
	 * @return bool
	 */
	private static function fits_in_memory( int $size ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		// The body is held about once; twice leaves a margin.
		return $limit <= 0 || $size * 2 < $limit - memory_get_usage();
	}

	/**
	 * The error of one parallel response, or null when it succeeded.
	 *
	 * @param string $provider Provider class.
	 * @param mixed  $response Requests response, or the exception Requests returned for it.
	 * @param string $filename File the body was streamed to, or ''.
	 * @return \WP_Error|null
	 */
	private static function response_error( string $provider, $response, string $filename = '' ): ?\WP_Error {
		if ( $response instanceof \Exception ) {
			return new \WP_Error( 'HttpError', $response->getMessage() );
		}
		$status = (int) ( $response->status_code ?? 0 );
		if ( $status >= 200 && $status < 300 ) {
			return null;
		}

		// A streamed response keeps the error XML in its file.
		$body = '' === $filename ? ( $response->body ?? '' ) : file_get_contents( $filename ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return self::get_response_error( $provider, (string) $body, $status );
	}

	/**
	 * The error of a failed storage API response.
	 *
	 * @param string $provider Provider class.
	 * @param string $body     Response body.
	 * @param int    $status   HTTP status.
	 * @return \WP_Error
	 */
	private static function get_response_error( string $provider, string $body, int $status ): \WP_Error {
		$xml = self::parse_xml( $provider, $body );
		if ( is_wp_error( $xml ) ) {
			$code = 'Http' . $status;
			/* translators: 1: offload provider name, 2: HTTP status code. */
			$message = sprintf( __( '%1$s returned HTTP status %2$d.', 'bili-media-offload' ), $provider::get_name(), $status );
		} else {
			$code    = trim( (string) $xml->Code ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML tag name.
			$message = trim( (string) $xml->Message ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- S3 XML tag name.
		}
		if ( in_array( $code, self::INVALID_CREDENTIAL_CODES, true ) ) {
			self::forget_verified_credentials( $provider );
		}
		if ( '' === $message ) {
			/* translators: %s: offload provider name. */
			$message = sprintf( __( '%s request failed.', 'bili-media-offload' ), $provider::get_name() );
		}

		return new \WP_Error( '' !== $code ? $code : 'RequestFailed', $message );
	}

	/**
	 * SigV4 headers for one request.
	 *
	 * @param string                $method      HTTP method.
	 * @param string                $uri         Canonical URI path, already URI-encoded (as sent on the wire).
	 * @param array<string, string> $query       Query parameters.
	 * @param array<string, string> $headers     Request headers.
	 * @param string                $body        Request body.
	 * @param string                $region      Signing region.
	 * @param array                 $credentials Credentials.
	 * @return array<string, string> Headers with the signature.
	 */
	private static function sign( string $method, string $uri, array $query, array $headers, string $body, string $region, array $credentials ): array {
		$payload_hash = hash( 'sha256', $body );
		$amz_date     = gmdate( 'Ymd\\THis\\Z' );
		$short_date   = gmdate( 'Ymd' );

		$headers['x-amz-content-sha256'] = $payload_hash;
		$headers['x-amz-date']           = $amz_date;

		ksort( $headers );
		$canonical_headers = '';
		foreach ( $headers as $name => $value ) {
			$canonical_headers .= strtolower( $name ) . ':' . preg_replace( '/\\s+/', ' ', trim( (string) $value ) ) . "\n";
		}
		$signed_headers    = implode( ';', array_keys( $headers ) );
		$canonical_request = implode(
			"\n",
			array(
				strtoupper( $method ),
				$uri, // Callers pass an already-encoded path; encoding again would turn %40 into %2540.
				self::query_string( $query, false ),
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			)
		);
		$scope             = $short_date . '/' . $region . '/s3/aws4_request';
		$string_to_sign    = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );
		$signing_key       = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', 's3', hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $short_date, 'AWS4' . $credentials['secret_access_key'], true ), true ), true ), true );
		$signature         = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $credentials['access_key_id'] . '/' . $scope . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature;

		return $headers;
	}

	/**
	 * Sorted query string for signing.
	 *
	 * @param array<string, string> $query       Query parameters.
	 * @param bool                  $with_prefix Whether to start with a question mark.
	 * @return string
	 */
	private static function query_string( array $query, bool $with_prefix = true ): string {
		$parts = array();
		ksort( $query );
		foreach ( $query as $key => $value ) {
			$parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		}
		$result = implode( '&', $parts );

		return $with_prefix && '' !== $result ? '?' . $result : $result;
	}
}
