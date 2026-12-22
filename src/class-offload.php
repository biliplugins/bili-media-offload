<?php
/**
 * Media offloading: uploads, bulk tools, serving offloaded files and URL replacement.
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The offload feature.
 */
class Offload {

	/**
	 * Attachment meta key holding an item's offload state.
	 */
	const META_KEY = 'bilimo_offload_data';

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'bili-media-offload/v1';

	/**
	 * Setting (bool) turning offloading on.
	 */
	const SETTING_ENABLED = 'offload';

	/**
	 * Setting (array) with the selected `service` and its own fields.
	 */
	const SETTING_KEY = 'offload_setting';

	/**
	 * Field in SETTING_KEY naming the selected service (e.g. `s3`).
	 */
	const SETTING_SERVICE = 'service';

	/**
	 * Field in META_KEY naming the service that owns the item.
	 */
	const SERVICE_FIELD = 'offload_service';

	/**
	 * Field in META_KEY that is true once every file of the item is offloaded.
	 */
	const OFFLOADED_FIELD = 'offloaded';

	/**
	 * Field in META_KEY set once Delete Local Files removed the item's local files.
	 */
	const LOCAL_DELETED_FIELD = 'local_deleted';

	/**
	 * Field in META_KEY listing the sizes whose last offload attempt failed.
	 */
	const FAILED_FIELD = 'sizes_not_offloaded';

	/**
	 * Size name used for the original file.
	 */
	const ORIGINAL_SIZE = 'full';

	/**
	 * Provider class of each built-in service.
	 *
	 * @var array<string, string>
	 */
	const PROVIDERS = array(
		Amazon_S3::ID     => Amazon_S3::class,
		Cloudflare_R2::ID => Cloudflare_R2::class,
	);

	/**
	 * Methods every provider class must have. `SERVER_FIELDS`, `SERVER_WRITTEN`, `FORM_FIELDS` and `REGIONS`
	 * constants and an `enable_public_access()` method are optional.
	 *
	 * @var string[]
	 */
	const PROVIDER_METHODS = array(
		'get_name',
		'can_serve',
		'get_object_url',
		'get_service_data',
		'get_request_location',
		'get_credentials',
		'has_config_credentials',
		'is_connection_verified',
		'save_connection_fields',
		'test_connection',
		'list_buckets',
		'create_bucket',
		'put_objects',
		'download_objects',
		'delete_objects',
		'head_object',
		'is_bucket_public',
	);

	/**
	 * Bulk tools; only one runs at a time.
	 */
	const OFFLOAD      = 'offload';
	const DOWNLOAD     = 'download';
	const DELETE       = 'delete';
	const DELETE_LOCAL = 'delete_local';

	/**
	 * Action Scheduler hook and group, and worker method, of each bulk tool. New uploads use the offload queue.
	 *
	 * @var array<string, array{hook: string, group: string, worker: string}>
	 */
	const JOBS = array(
		self::OFFLOAD      => array(
			'hook'   => 'bilimo_offload_attachment',
			'group'  => 'bilimo_offload',
			'worker' => 'process_attachment',
		),
		self::DOWNLOAD     => array(
			'hook'   => 'bilimo_offload_bulk_download_attachment',
			'group'  => 'bilimo_offload_bulk_download',
			'worker' => 'restore_attachment',
		),
		self::DELETE       => array(
			'hook'   => 'bilimo_offload_bulk_delete_attachment',
			'group'  => 'bilimo_offload_bulk_delete',
			'worker' => 'delete_offloaded_files',
		),
		self::DELETE_LOCAL => array(
			'hook'   => 'bilimo_offload_bulk_delete_local_attachment',
			'group'  => 'bilimo_offload_bulk_delete_local',
			'worker' => 'delete_local_files',
		),
	);

	/**
	 * IDs read per query while collecting a bulk tool's items.
	 */
	const PAGE_SIZE = 1000;

	/**
	 * Posts and postmeta rows read per batch while replacing URLs.
	 */
	const POST_BATCH = 100;
	const META_BATCH = 200;

	/**
	 * Providers resolved by get_providers(), once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static $providers = null;

	/**
	 * Uploads of this request waiting to be queued at shutdown.
	 *
	 * @var int[]
	 */
	private static $uploads = array();

	/**
	 * True while local URLs are needed even for offloaded files.
	 *
	 * @var bool
	 */
	private static $suppressed = false;

	/*
	 * Setup.
	 */

	/**
	 * Add the feature's hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'cli_init', array( self::class, 'register_commands' ) );

		foreach ( self::JOBS as $job ) {
			add_action( $job['hook'], array( self::class, $job['worker'] ) );
			Utils::register_queue( $job['group'] );
		}
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'queue_attachment' ), 10, 2 );
		add_action( 'update_option_' . Utils::OPTION_KEY, array( self::class, 'bring_back_on_provider_change' ), 10, 2 );
		add_action( 'delete_attachment', array( self::class, 'delete_attachment_objects' ) );

		// Serve offloaded files from the provider that offloaded them.
		add_filter( 'wp_get_attachment_url', array( self::class, 'filter_attachment_url' ), 10, 2 );
		add_filter( 'wp_get_attachment_image_src', array( self::class, 'filter_attachment_image_src' ), 10, 2 );
		add_filter( 'wp_calculate_image_srcset', array( self::class, 'filter_srcset' ), 10, 5 );
		add_filter( 'bilimo_attachment_delivery_url', array( self::class, 'filter_delivery_url' ), 10, 2 );

		// Bili Plugins Media Dedupler, when it is active: find and write offloaded URLs, and protect the offload record.
		add_filter( 'bilimd_attachment_variant_url_sets', array( self::class, 'filter_variant_url_sets' ), 10, 3 );
		add_filter( 'bilimd_attachment_stored_variant_urls', array( self::class, 'filter_stored_variant_urls' ), 10, 3 );
		add_filter( 'bilimd_protected_meta_keys', array( self::class, 'filter_protected_meta_keys' ) );
	}

	/**
	 * Deactivation: cancel this plugin's waiting background tasks.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		foreach ( self::JOBS as $job ) {
			Utils::clear_queue( $job['group'] );
		}
	}

	/*
	 * Providers.
	 */

	/**
	 * Every offload provider, by service identifier; the filter runs once per request.
	 *
	 * @return array<string, string>
	 */
	public static function get_providers(): array {
		if ( null === self::$providers ) {
			/**
			 * Filters the offload providers. Each class needs an `ID` constant and the methods in PROVIDER_METHODS.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, string> $providers Service identifier => provider class.
			 */
			$providers       = (array) apply_filters( 'bilimo_offload_providers', self::PROVIDERS );
			self::$providers = array_filter( $providers, array( self::class, 'is_provider' ), ARRAY_FILTER_USE_BOTH );
		}

		return self::$providers;
	}

	/**
	 * Whether a class is a complete provider for a service.
	 *
	 * @param mixed      $provider Provider class.
	 * @param int|string $service  Service identifier.
	 * @return bool
	 */
	private static function is_provider( $provider, $service ): bool {
		if ( ! is_string( $provider ) || ! class_exists( $provider ) || ! defined( $provider . '::ID' ) || constant( $provider . '::ID' ) !== $service ) {
			return false;
		}
		foreach ( self::PROVIDER_METHODS as $method ) {
			if ( ! is_callable( array( $provider, $method ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One of a provider's optional array constants.
	 *
	 * @param string $provider Provider class.
	 * @param string $name     Constant name.
	 * @return array Empty when the provider doesn't have it.
	 */
	private static function get_provider_constant( string $provider, string $name ): array {
		return defined( $provider . '::' . $name ) ? (array) constant( $provider . '::' . $name ) : array();
	}

	/**
	 * A service's provider class.
	 *
	 * @param string $service Service identifier.
	 * @return string Provider class, or '' when unknown.
	 */
	public static function get_provider( string $service ): string {
		return self::get_providers()[ $service ] ?? '';
	}

	/**
	 * Regions a bucket can be created in.
	 *
	 * @param string $provider Provider class.
	 * @return array<string, string> Slug => name.
	 */
	public static function get_regions( string $provider ): array {
		/**
		 * Filters the regions a bucket can be created in for a provider.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $regions Slug => name.
		 * @param string                $service Service identifier.
		 */
		return (array) apply_filters( 'bilimo_offload_regions', self::get_provider_constant( $provider, 'REGIONS' ), $provider::ID );
	}

	/**
	 * Providers for the provider choice in the settings.
	 *
	 * @return array<int, array{value: string, label: string, regions: array<string, string>}>
	 */
	public static function get_client_providers(): array {
		$providers = array();
		foreach ( self::get_providers() as $service => $provider ) {
			$providers[] = array(
				'value'   => $service,
				'label'   => $provider::get_name(),
				'regions' => self::get_regions( $provider ),
			);
		}

		return $providers;
	}

	/**
	 * Credentials status of each provider, for the settings page.
	 *
	 * @return array<string, array{configured: bool, locked: bool, verified: bool}>
	 */
	public static function get_client_credentials(): array {
		$status = array();
		foreach ( self::get_providers() as $service => $provider ) {
			$locked             = $provider::has_config_credentials();
			$status[ $service ] = array(
				'configured' => $locked || null !== $provider::get_credentials(),
				'locked'     => $locked,
				'verified'   => $provider::is_connection_verified(),
			);
		}

		return $status;
	}

	/*
	 * Settings.
	 */

	/**
	 * Whether offloading is on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return true === Utils::get_settings()[ self::SETTING_ENABLED ];
	}

	/**
	 * The offload service selected in the settings, when offloading is on.
	 *
	 * @return string Service identifier (e.g. `s3`), or '' when offloading is off.
	 */
	public static function get_active_service(): string {
		if ( ! self::is_enabled() ) {
			return '';
		}

		return (string) ( Utils::get_offload_setting()[ self::SETTING_SERVICE ] ?? '' );
	}

	/**
	 * Whether offloading is on with the given service selected.
	 *
	 * @param string $service Service identifier.
	 * @return bool
	 */
	public static function is_service_active( string $service ): bool {
		return '' !== $service && self::get_active_service() === $service;
	}

	/**
	 * The selected provider class; Amazon_S3 when none is selected.
	 *
	 * @return string
	 */
	public static function get_selected_provider(): string {
		$provider = self::get_provider( self::get_active_service() );

		return '' !== $provider ? $provider : Amazon_S3::class;
	}

	/**
	 * Whether the selected provider is ready to offload: a location saved and credentials.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		$provider = self::get_selected_provider();

		return $provider::can_serve() && null !== $provider::get_credentials();
	}

	/**
	 * Bucket and region of the selected provider's location.
	 *
	 * @return array{bucket: string, region: string}
	 */
	public static function get_selected_location(): array {
		$provider = self::get_selected_provider();

		return $provider::get_request_location( $provider::get_service_data() );
	}

	/**
	 * Whether a provider's bucket (default: the selected provider's) can serve offloaded media publicly.
	 *
	 * @param string $provider Provider class; '' for the selected one.
	 * @return array{deliverable: bool|null, checked_at: string}
	 */
	public static function check_delivery( string $provider = '' ): array {
		$provider    = '' !== $provider ? $provider : self::get_selected_provider();
		$location    = $provider::get_request_location( $provider::get_service_data() );
		$deliverable = '' !== $location['bucket'] && '' !== $location['region'] ? $provider::is_bucket_public( $location['bucket'], $location['region'] ) : null;

		return array(
			'deliverable' => $deliverable,
			'checked_at'  => current_time( 'mysql', true ),
		);
	}

	/**
	 * All settings as sent to the browser, without credentials; offload_setting as an object.
	 *
	 * @return array
	 */
	public static function get_client_settings(): array {
		$settings = Utils::get_settings();
		$setting  = Utils::get_offload_setting();
		foreach ( self::get_providers() as $provider ) {
			$setting = array_diff_key( $setting, array_flip( self::get_provider_constant( $provider, 'SERVER_FIELDS' ) ) );
		}

		/**
		 * Filters offload_setting before it is sent to the browser; credentials are already removed.
		 *
		 * @since 1.0.0
		 *
		 * @param array $setting offload_setting.
		 */
		$settings[ self::SETTING_KEY ] = (object) (array) apply_filters( 'bilimo_offload_setting_for_client', $setting );

		return $settings;
	}

	/**
	 * Save offload_setting from the settings form: only known fields, and never the ones only the server writes.
	 *
	 * @param array $form offload_setting sent by the form.
	 * @return void
	 */
	private static function save_setting_from_form( array $form ): void {
		$stored  = Utils::get_offload_setting();
		$service = sanitize_key( is_scalar( $form[ self::SETTING_SERVICE ] ?? '' ) ? (string) ( $form[ self::SETTING_SERVICE ] ?? '' ) : '' );
		$setting = array( self::SETTING_SERVICE => '' !== self::get_provider( $service ) ? $service : '' );
		foreach ( self::get_providers() as $provider ) {
			foreach ( self::get_provider_constant( $provider, 'FORM_FIELDS' ) as $field ) {
				if ( isset( $form[ $field ] ) && is_scalar( $form[ $field ] ) ) {
					$setting[ $field ] = sanitize_text_field( (string) $form[ $field ] );
				}
			}
			foreach ( array_merge( self::get_provider_constant( $provider, 'SERVER_FIELDS' ), self::get_provider_constant( $provider, 'SERVER_WRITTEN' ) ) as $field ) {
				if ( '' !== (string) ( $stored[ $field ] ?? '' ) ) {
					$setting[ $field ] = $stored[ $field ];
				}
			}
		}

		/**
		 * Filters offload_setting from the settings form before it is saved.
		 *
		 * @since 1.0.0
		 *
		 * @param array $setting offload_setting to save.
		 */
		Utils::update_setting( self::SETTING_KEY, (array) apply_filters( 'bilimo_offload_setting_before_save', $setting ) );
	}

	/*
	 * Offload state of each attachment.
	 */

	/**
	 * The stored offload meta, whichever service owns it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	private static function get_raw_meta( int $attachment_id ): array {
		$meta = get_post_meta( $attachment_id, self::META_KEY, true );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * The service owning an attachment's offload meta.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Service identifier, or '' when none.
	 */
	public static function get_service( int $attachment_id ): string {
		return (string) ( self::get_raw_meta( $attachment_id )[ self::SERVICE_FIELD ] ?? '' );
	}

	/**
	 * A service's stored offload state for an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return array Stored fields; empty when the item has none or another service owns it.
	 */
	public static function get_meta( int $attachment_id, string $service ): array {
		$meta = self::get_raw_meta( $attachment_id );

		return '' !== $service && ( $meta[ self::SERVICE_FIELD ] ?? '' ) === $service ? $meta : array();
	}

	/**
	 * A service's offload state for an attachment, every field typed; empty when another service owns it.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return array{offloaded: bool, offload_service: string, service_data: array, object_key: string, sizes_offloaded: array<string, string>, sizes_not_offloaded: array<string, string>, local_deleted: bool}
	 */
	public static function get_data( int $attachment_id, string $service ): array {
		$meta = self::get_meta( $attachment_id, $service );

		return array(
			self::OFFLOADED_FIELD     => true === ( $meta[ self::OFFLOADED_FIELD ] ?? false ),
			self::SERVICE_FIELD       => $service,
			'service_data'            => is_array( $meta['service_data'] ?? null ) ? $meta['service_data'] : array(),
			'object_key'              => (string) ( $meta['object_key'] ?? '' ),
			'sizes_offloaded'         => array_map( 'strval', is_array( $meta['sizes_offloaded'] ?? null ) ? $meta['sizes_offloaded'] : array() ),
			self::FAILED_FIELD        => array_map( 'strval', is_array( $meta[ self::FAILED_FIELD ] ?? null ) ? $meta[ self::FAILED_FIELD ] : array() ),
			self::LOCAL_DELETED_FIELD => true === ( $meta[ self::LOCAL_DELETED_FIELD ] ?? false ),
		);
	}

	/**
	 * Store a service's offload state for an attachment, replacing another service's state.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @param array  $meta          Fields to store.
	 * @return void
	 */
	public static function set_meta( int $attachment_id, string $service, array $meta ): void {
		$meta                        = array_merge( self::get_data( 0, '' ), $meta );
		$meta[ self::SERVICE_FIELD ] = $service;
		update_post_meta( $attachment_id, self::META_KEY, $meta );
	}

	/**
	 * Merge changes into a service's offload state for an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @param array  $changes       Fields to overwrite.
	 * @return void
	 */
	public static function update_meta( int $attachment_id, string $service, array $changes ): void {
		self::set_meta( $attachment_id, $service, array_merge( self::get_meta( $attachment_id, $service ), $changes ) );
	}

	/**
	 * Remove a service's offload state from an attachment; another service's state is kept.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return void
	 */
	public static function delete_meta( int $attachment_id, string $service ): void {
		if ( ! empty( self::get_meta( $attachment_id, $service ) ) ) {
			delete_post_meta( $attachment_id, self::META_KEY );
		}
	}

	/**
	 * Whether an attachment is fully offloaded by a service ('' for any).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier; '' for any.
	 * @return bool
	 */
	public static function is_offloaded( int $attachment_id, string $service = '' ): bool {
		if ( $attachment_id <= 0 ) {
			return false;
		}
		$meta = '' === $service ? self::get_raw_meta( $attachment_id ) : self::get_meta( $attachment_id, $service );

		return true === ( $meta[ self::OFFLOADED_FIELD ] ?? false );
	}

	/**
	 * Count of non-trashed items fully offloaded by each provider.
	 *
	 * @return array<string, int> Service identifier => count.
	 */
	private static function get_offloaded_counts(): array {
		$counts = array();
		foreach ( array_keys( self::get_providers() ) as $service ) {
			$condition          = self::offloaded_sql( $service );
			$counts[ $service ] = (int) self::query( 'get_var', self::media_sql( 'COUNT(*)', $condition['sql'] ), $condition['params'] );
		}

		return $counts;
	}

	/**
	 * SQL condition (on `media.ID`) matching attachments fully offloaded by a service.
	 *
	 * @param string $service      Service identifier.
	 * @param array  $service_data Field => scalar value pairs the stored meta must hold (service_data fields, or `local_deleted`); empty for any.
	 * @return array{sql: string, params: string[]}
	 */
	public static function offloaded_sql( string $service, array $service_data = array() ): array {
		global $wpdb;

		$sql    = "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} AS offload_meta WHERE offload_meta.post_id = media.ID AND offload_meta.meta_key = %s AND offload_meta.meta_value LIKE %s AND offload_meta.meta_value LIKE %s";
		$params = array( self::META_KEY, self::get_service_like( $service ), self::like_field( self::OFFLOADED_FIELD, true ) );
		foreach ( $service_data as $field => $value ) {
			$sql     .= ' AND offload_meta.meta_value LIKE %s';
			$params[] = self::like_field( (string) $field, $value );
		}

		return array(
			'sql'    => $sql . ' )',
			'params' => $params,
		);
	}

	/**
	 * SQL condition (on `media.ID`) matching items whose offload meta belongs to another service.
	 *
	 * @param string $service Service identifier.
	 * @return array{sql: string, params: string[]}
	 */
	public static function other_service_sql( string $service ): array {
		global $wpdb;

		return array(
			'sql'    => "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} AS other_meta WHERE other_meta.post_id = media.ID AND other_meta.meta_key = %s AND other_meta.meta_value NOT LIKE %s )",
			'params' => array( self::META_KEY, self::get_service_like( $service ) ),
		);
	}

	/**
	 * SQL LIKE pattern matching offload meta owned by a service.
	 *
	 * @param string $service Service identifier.
	 * @return string
	 */
	private static function get_service_like( string $service ): string {
		return self::like_field( self::SERVICE_FIELD, $service );
	}

	/**
	 * LIKE pattern matching one serialized field => value pair.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Scalar value.
	 * @return string
	 */
	private static function like_field( string $field, $value ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( serialize( $field ) . serialize( $value ) ) . '%'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Builds the text WordPress stores for this field; nothing is unserialized.
	}

	/*
	 * Files and object keys.
	 */

	/**
	 * Records for an attachment's original and generated sizes; sizes sharing one file get one record.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array{relative_path: string, content_type: string, sizes: string[]}>
	 */
	private static function get_attachment_files( int $attachment_id ): array {
		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$metadata      = wp_get_attachment_metadata( $attachment_id );

		$files = array();
		$add   = static function ( string $relative_path, string $size ) use ( &$files ) {
			if ( ! isset( $files[ $relative_path ] ) ) {
				$file_type               = wp_check_filetype( $relative_path );
				$files[ $relative_path ] = array(
					'relative_path' => ltrim( str_replace( '\\', '/', $relative_path ), '/' ),
					'content_type'  => ! empty( $file_type['type'] ) ? $file_type['type'] : 'application/octet-stream',
					'sizes'         => array(),
				);
			}
			$files[ $relative_path ]['sizes'][] = $size;
		};

		if ( '' !== $attached_file ) {
			$add( $attached_file, self::ORIGINAL_SIZE );
		}

		if ( is_array( $metadata ) && ! empty( $metadata['file'] ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$directory = trailingslashit( dirname( (string) $metadata['file'] ) );
			foreach ( $metadata['sizes'] as $size_name => $size ) {
				if ( ! empty( $size['file'] ) ) {
					$add( $directory . ltrim( (string) $size['file'], '/' ), (string) $size_name );
				}
			}
		}

		return array_values( $files );
	}

	/**
	 * Resolve an existing uploads-relative file path.
	 *
	 * @param string $relative_path Relative path.
	 * @return string|\WP_Error
	 */
	public static function get_local_path( string $relative_path ) {
		$uploads = wp_get_upload_dir();
		$base    = realpath( (string) $uploads['basedir'] );
		$path    = realpath( trailingslashit( (string) $uploads['basedir'] ) . ltrim( $relative_path, '/' ) );

		if ( false === $base || false === $path || ! self::is_inside( $path, $base ) ) {
			return new \WP_Error( 'LocalFileNotFound', 'The local media file does not exist in the uploads directory.' );
		}

		return $path;
	}

	/**
	 * Resolve a safe destination for an uploads-relative path.
	 *
	 * @param string $relative_path    Relative uploads path.
	 * @param bool   $create_directory Whether to create its parent directory.
	 * @return string|\WP_Error
	 */
	public static function get_local_destination_path( string $relative_path, bool $create_directory = true ) {
		$uploads       = wp_get_upload_dir();
		$base          = realpath( (string) $uploads['basedir'] );
		$relative_path = ltrim( str_replace( '\\', '/', $relative_path ), '/' );
		$segments      = explode( '/', $relative_path );
		if ( false === $base || '' === $relative_path || in_array( '..', $segments, true ) ) {
			return new \WP_Error( 'InvalidLocalPath', 'The media path is not inside the uploads directory.' );
		}

		$path      = trailingslashit( $base ) . implode( DIRECTORY_SEPARATOR, $segments );
		$directory = dirname( $path );
		if ( $create_directory && ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return new \WP_Error( 'LocalDirectoryError', 'The local media directory could not be created.' );
		}
		if ( ! $create_directory ) {
			return $path;
		}

		$real_directory = realpath( $directory );
		if ( false === $real_directory || ( $real_directory !== $base && ! self::is_inside( $real_directory, $base ) ) ) {
			return new \WP_Error( 'InvalidLocalPath', 'The media path is not inside the uploads directory.' );
		}

		return $path;
	}

	/**
	 * Whether a resolved path is inside a directory.
	 *
	 * @param string $path      Resolved path.
	 * @param string $directory Resolved directory.
	 * @return bool
	 */
	private static function is_inside( string $path, string $directory ): bool {
		return 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $directory ) ) );
	}

	/**
	 * Object key for an uploads-relative path, e.g. `example.com/wp-content/uploads/2026/11/photo.jpeg`.
	 *
	 * @param string $relative_path Local uploads-relative path.
	 * @return string
	 */
	public static function get_object_key( string $relative_path ): string {
		$relative = ltrim( str_replace( '\\', '/', $relative_path ), '/' );

		return implode( '/', array_filter( array( self::get_key_prefix(), $relative ), 'strlen' ) );
	}

	/**
	 * Object key prefix: the site host and uploads path, e.g. `example.com/wp-content/uploads`.
	 *
	 * @return string
	 */
	public static function get_key_prefix(): string {
		$uploads = wp_get_upload_dir();
		$parsed  = wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ) );
		$parsed  = is_array( $parsed ) ? $parsed : array();
		$host    = strtolower( (string) ( $parsed['host'] ?? '' ) );
		$path    = trim( rawurldecode( (string) ( $parsed['path'] ?? '' ) ), '/' );

		return implode( '/', array_filter( array( $host, $path ), 'strlen' ) );
	}

	/**
	 * Object key of one of an attachment's offloaded files, next to the original's key.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @param string $file_name     File name (basename) of the original or a size.
	 * @return string '' when the item isn't offloaded by $service or that file wasn't offloaded.
	 */
	public static function get_file_object_key( int $attachment_id, string $service, string $file_name ): string {
		$data = self::get_data( $attachment_id, $service );
		if ( '' === $file_name || '' === $data['object_key'] || ! in_array( $file_name, $data['sizes_offloaded'], true ) ) {
			return '';
		}

		$directory = dirname( $data['object_key'] );

		return '.' === $directory ? $file_name : $directory . '/' . $file_name;
	}

	/**
	 * File names an attachment has offloaded with a service (each once).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return string[]
	 */
	public static function get_offloaded_files( int $attachment_id, string $service ): array {
		return array_values( array_unique( array_filter( self::get_data( $attachment_id, $service )['sizes_offloaded'], 'strlen' ) ) );
	}

	/**
	 * Object keys of every file an attachment offloaded with a service, from its stored record.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return string[]
	 */
	public static function get_offloaded_object_keys( int $attachment_id, string $service ): array {
		$keys = array();
		foreach ( self::get_offloaded_files( $attachment_id, $service ) as $file_name ) {
			$keys[] = self::get_file_object_key( $attachment_id, $service, $file_name );
		}

		return $keys;
	}

	/*
	 * Offload one attachment.
	 */

	/**
	 * `wp_generate_attachment_metadata`: queue an upload for offloading once its sizes are generated.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public static function queue_attachment( $metadata, $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id && self::is_ready() ) {
			// The metadata is saved after this filter, so queue at shutdown.
			if ( ! self::$uploads ) {
				add_action( 'shutdown', array( self::class, 'queue_uploads' ) );
			}
			self::$uploads[ $attachment_id ] = $attachment_id;
		}

		return $metadata;
	}

	/**
	 * Queue this request's uploads for offloading.
	 *
	 * @return void
	 */
	public static function queue_uploads(): void {
		$job = self::JOBS[ self::OFFLOAD ];
		foreach ( self::$uploads as $attachment_id ) {
			Utils::add_to_queue( $job['group'], $job['hook'], array( 'media_id' => $attachment_id ) );
		}
		self::$uploads = array();
		Utils::start_queue( $job['group'] );
	}

	/**
	 * Offload worker: upload every local file of one attachment to the selected bucket.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 */
	public static function process_attachment( $media_id ): void {
		$media_id = absint( $media_id );
		if ( ! $media_id || ! self::is_ready() || 'attachment' !== get_post_type( $media_id ) ) {
			return;
		}

		$provider = self::get_selected_provider();
		$owner    = self::get_service( $media_id );
		// Another provider's item waits until it has been brought back.
		if ( '' !== $owner && $provider::ID !== $owner ) {
			return;
		}

		$location      = self::get_selected_location();
		$files         = self::get_attachment_files( $media_id );
		$meta          = self::get_data( $media_id, $provider::ID );
		$was_offloaded = $meta['offloaded'];
		if ( '' === $location['bucket'] || '' === $location['region'] || empty( $files ) ) {
			if ( ! $was_offloaded ) {
				self::update_meta( $media_id, $provider::ID, array( 'offloaded' => false ) );
			}
			return;
		}

		// Same bucket and keys as the stored record (e.g. only R2's public URL changed): sizes offloaded earlier can be kept.
		$target         = $provider::get_service_data();
		$same_target    = $meta['service_data'] === $target;
		$same_bucket    = $location === $provider::get_request_location( $meta['service_data'] ) && self::get_object_key( $files[0]['relative_path'] ) === $meta['object_key'];
		$target_changed = $was_offloaded && ! $same_target;
		$previous_sizes = $same_bucket ? $meta['sizes_offloaded'] : array();
		$uploaded       = array(); // Size name => file name.
		$failed         = array(); // Size name => reason.

		if ( $target_changed && ! $same_bucket ) {
			$restored = self::restore_missing_files( $media_id, $provider );
			if ( is_wp_error( $restored ) ) {
				foreach ( $files as $file ) {
					$failed += array_fill_keys( $file['sizes'], 'SourceRestoreFailed: ' . $restored->get_error_message() );
				}
				self::update_meta( $media_id, $provider::ID, array( self::FAILED_FIELD => $failed ) );
				return;
			}
		}

		// Files offloaded before to this bucket are kept when the bucket still has them; the rest upload in parallel.
		$to_upload = array();
		foreach ( $files as $index => $file ) {
			$key       = self::get_object_key( $file['relative_path'] );
			$file_name = basename( $file['relative_path'] );
			$exists    = in_array( $file_name, $previous_sizes, true ) ? $provider::head_object( $location['bucket'], $key, $location['region'] ) : false;
			if ( true === $exists ) {
				$uploaded += array_fill_keys( $file['sizes'], $file_name );
				continue;
			}

			$path = is_wp_error( $exists ) ? $exists : self::get_local_path( $file['relative_path'] );
			if ( is_wp_error( $path ) ) {
				$failed += array_fill_keys( $file['sizes'], self::get_failure_reason( $path ) );
				continue;
			}
			$to_upload[ $index ] = array(
				'key'  => $key,
				'path' => $path,
				'type' => $file['content_type'],
			);
		}

		// A 2xx PUT response means the bucket has durably stored the object, so no follow-up HEAD is needed.
		$put_count = 0;
		foreach ( $provider::put_objects( $location['bucket'], $to_upload, $location['region'] ) as $index => $error ) {
			$file = $files[ $index ];
			if ( null === $error ) {
				$uploaded += array_fill_keys( $file['sizes'], basename( $file['relative_path'] ) );
				++$put_count;
			} else {
				$failed += array_fill_keys( $file['sizes'], self::get_failure_reason( $error ) );
			}
		}
		$all_uploaded = empty( $failed );

		$changes = array( self::FAILED_FIELD => $failed );
		// Files were uploaded from this server, so it holds local files again.
		if ( $put_count && $meta[ self::LOCAL_DELETED_FIELD ] ) {
			$changes[ self::LOCAL_DELETED_FIELD ] = false;
		}
		if ( $all_uploaded || ! $was_offloaded ) {
			// The original file is first; its key locates every size file.
			$changes += array(
				'offloaded'       => $all_uploaded,
				'service_data'    => $target,
				'object_key'      => self::get_object_key( $files[0]['relative_path'] ),
				'sizes_offloaded' => array_merge( $previous_sizes, $uploaded ),
			);
		} elseif ( $same_bucket ) {
			// Still offloaded; some new or changed size failed.
			$changes['sizes_offloaded'] = array_merge( $previous_sizes, $uploaded );
		}

		// Remote URLs in the old bucket, read before the meta points at the new one.
		$previous_remote_urls = $all_uploaded && $target_changed
			? self::get_variant_urls( $media_id, self::get_local_variant_urls( $media_id ) )
			: array();

		self::update_meta( $media_id, $provider::ID, $changes );

		// Newly offloaded, or moved to another bucket: point stored content and
		// postmeta at the remote files (items offloaded earlier are left as they are).
		if ( $all_uploaded && ( ! $was_offloaded || $target_changed ) ) {
			self::replace_content_urls_with_remote( $media_id, $previous_remote_urls );
		}
	}
	/**
	 * Reason stored in sizes_not_offloaded for a failed file.
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private static function get_failure_reason( \WP_Error $error ): string {
		return $error->get_error_code() . ': ' . $error->get_error_message();
	}

	/**
	 * `delete_attachment`: delete an item's remote files; a failure never blocks the deletion.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public static function delete_attachment_objects( $attachment_id ): void {
		$attachment_id = absint( $attachment_id );
		$provider      = self::get_provider( self::get_service( $attachment_id ) );
		if ( '' === $provider || null === $provider::get_credentials() ) {
			return;
		}

		$keys     = self::get_offloaded_object_keys( $attachment_id, $provider::ID );
		$location = $provider::get_request_location( self::get_data( $attachment_id, $provider::ID )['service_data'] );
		if ( ! empty( $keys ) && '' !== $location['bucket'] ) {
			$provider::delete_objects( $location['bucket'], $keys, $location['region'] );
		}
	}

	/*
	 * Bulk tools.
	 */

	/**
	 * Start a bulk tool: queue every eligible attachment.
	 *
	 * @param string $tool A key of JOBS.
	 * @return array<string, mixed>|false get_status(), `{error: busy|other_provider|not_deliverable}`,
	 *                                    or false when offloading is unavailable.
	 */
	public static function start_tool( string $tool ) {
		// Bringing files back needs only each item's own provider, so the selected one may not be set up yet.
		$available = self::DOWNLOAD === $tool ? self::is_enabled() : self::is_ready();
		if ( ! isset( self::JOBS[ $tool ] ) || ! $available ) {
			return false;
		}
		if ( self::is_busy( $tool ) ) {
			return array( 'error' => 'busy' );
		}
		// Offload starts only once every item another provider holds has been brought back.
		if ( self::OFFLOAD === $tool && self::get_status()['other_provider'] ) {
			return array( 'error' => 'other_provider' );
		}
		// Local files are deleted only while the bucket can serve the media.
		if ( self::DELETE_LOCAL === $tool && false === self::check_delivery()['deliverable'] ) {
			return array( 'error' => 'not_deliverable' );
		}

		$job       = self::JOBS[ $tool ];
		$condition = self::get_tool_condition( $tool );
		$sql       = self::media_sql( 'media.ID', $condition['sql'], 'AND media.ID > %d ORDER BY media.ID ASC LIMIT %d' );
		$after_id  = 0;
		do {
			$params = array_merge( $condition['params'], array( $after_id, self::PAGE_SIZE ) );
			$ids    = array_map( 'intval', (array) self::query( 'get_col', $sql, $params ) );
			foreach ( $ids as $media_id ) {
				Utils::add_to_queue( $job['group'], $job['hook'], array( 'media_id' => $media_id ) );
			}
			$after_id   = (int) end( $ids );
			$page_count = count( $ids );
		} while ( self::PAGE_SIZE === $page_count );
		Utils::start_queue( $job['group'] );

		return self::get_status();
	}

	/**
	 * Status of every bulk tool for REST, from one count query.
	 *
	 * @return array{busy: bool, offload: array, download: array, delete: array, delete_local: array} Per tool `{eligible_count, in_queue}`; offload adds `total_count`, `offloaded_count`.
	 */
	public static function get_status(): array {
		$target    = self::selected_offloaded_sql( true );
		$any       = self::selected_offloaded_sql();
		$other     = self::other_provider_sql();
		$local     = self::local_deleted_sql();
		$select    = 'COUNT(*) AS total_count, SUM(CASE WHEN ' . $target['sql'] . ' THEN 1 ELSE 0 END) AS offloaded_count, SUM(CASE WHEN ' . $any['sql'] . ' THEN 1 ELSE 0 END) AS offloaded_any, SUM(CASE WHEN ' . $other['sql'] . ' THEN 1 ELSE 0 END) AS other_count, SUM(CASE WHEN ' . $local['sql'] . ' THEN 1 ELSE 0 END) AS local_deleted_count';
		$counts    = array_map( 'intval', (array) self::query( 'get_row', self::media_sql( $select, '1 = 1' ), array_merge( $target['params'], $any['params'], $other['params'], $local['params'] ) ) );
		$total     = $counts['total_count'] ?? 0;
		$offloaded = $counts['offloaded_count'] ?? 0;
		$others    = $counts['other_count'] ?? 0;
		$eligible  = array(
			self::OFFLOAD      => $total - $offloaded - $others,
			self::DOWNLOAD     => ( $counts['local_deleted_count'] ?? 0 ) + $others,
			self::DELETE       => $counts['offloaded_any'] ?? 0,
			self::DELETE_LOCAL => ( $counts['offloaded_any'] ?? 0 ) - ( $counts['local_deleted_count'] ?? 0 ),
		);

		// `other_provider`: items another provider holds still need bringing back.
		$status = array(
			'busy'           => false,
			'other_provider' => 0 < $others,
		);
		foreach ( self::JOBS as $tool => $job ) {
			$status[ $tool ] = array(
				'eligible_count' => $eligible[ $tool ],
				'in_queue'       => Utils::get_in_queue_count( $job['group'] ),
			);
			$status['busy']  = $status['busy'] || 0 < $status[ $tool ]['in_queue'];
		}
		$status[ self::OFFLOAD ] += array(
			'total_count'     => $total,
			'offloaded_count' => $offloaded,
		);

		return $status;
	}

	/**
	 * Whether any bulk tool (other than $except) has items waiting or running.
	 *
	 * @param string $except Tool to leave out; '' for none.
	 * @return bool
	 */
	public static function is_busy( string $except = '' ): bool {
		foreach ( self::JOBS as $tool => $job ) {
			if ( $except !== $tool && 0 < Utils::get_in_queue_count( $job['group'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Download worker: bring back one offloaded attachment's missing local files.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 * @throws \Exception When it fails, so Action Scheduler marks the action as failed.
	 */
	public static function restore_attachment( $media_id ): void {
		$media_id = absint( $media_id );
		$provider = self::get_item_provider( $media_id );
		if ( '' === $provider ) {
			return;
		}

		self::throw_error( self::restore_missing_files( $media_id, $provider ) );

		// Another provider's item: point content at the local files and release it; its remote copies are kept.
		if ( self::get_selected_provider() !== $provider ) {
			self::replace_content_urls_with_local( $media_id );
			self::delete_meta( $media_id, $provider::ID );
		}
	}

	/**
	 * Delete Offloaded Files worker: restore local files, then delete the remote objects and offload state.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 * @throws \Exception When it fails, so Action Scheduler marks the action as failed.
	 */
	public static function delete_offloaded_files( $media_id ): void {
		$media_id = absint( $media_id );
		$provider = self::get_item_provider( $media_id );
		if ( '' === $provider ) {
			return;
		}

		self::throw_error( self::restore_missing_files( $media_id, $provider ) );
		self::replace_content_urls_with_local( $media_id );
		$location = self::get_attachment_location( $media_id, $provider );
		foreach ( $provider::delete_objects( $location['bucket'], self::get_offloaded_object_keys( $media_id, $provider::ID ), $location['region'] ) as $error ) {
			self::throw_error( $error );
		}
		self::delete_meta( $media_id, $provider::ID );
	}

	/**
	 * Worker for Delete Local Files: delete the local files of one item that its offload record lists as offloaded.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 */
	public static function delete_local_files( $media_id ): void {
		$media_id = absint( $media_id );
		$provider = self::get_selected_provider();
		if ( ! $media_id || ! self::is_enabled() || ! self::is_offloaded( $media_id, $provider::ID ) ) {
			return;
		}

		$offloaded = self::get_offloaded_files( $media_id, $provider::ID );
		foreach ( self::get_attachment_files( $media_id ) as $file ) {
			if ( in_array( wp_basename( $file['relative_path'] ), $offloaded, true ) ) {
				$path = self::get_local_destination_path( $file['relative_path'], false );
				self::throw_error( $path );
				wp_delete_file( $path );
			}
		}
		self::update_meta( $media_id, $provider::ID, array( self::LOCAL_DELETED_FIELD => true ) );
	}

	/**
	 * The provider class to bring an item back from or delete it with.
	 *
	 * @param int $media_id Attachment ID.
	 * @return string '' when there is nothing to do.
	 * @throws \Exception When the item's provider is missing or not connected.
	 */
	private static function get_item_provider( int $media_id ): string {
		$service = self::get_service( $media_id );
		if ( ! $media_id || '' === $service || ! self::is_enabled() ) {
			return '';
		}
		$provider = self::get_provider( $service );
		if ( '' === $provider || null === $provider::get_credentials() ) {
			self::throw_error( new \WP_Error( 'ProviderUnavailable', 'The provider holding this media is not connected.' ) );
		}

		// The selected provider's items must be offloaded; another provider's are brought back in any state.
		return self::get_selected_provider() !== $provider || self::is_offloaded( $media_id, $provider::ID ) ? $provider : '';
	}

	/**
	 * Throw an error, so Action Scheduler marks the action as failed; anything else is ignored.
	 *
	 * @param mixed $error Result that may be a WP_Error.
	 * @return void
	 * @throws \Exception When it is an error.
	 */
	private static function throw_error( $error ): void {
		if ( is_wp_error( $error ) ) {
			throw new \Exception( esc_html( $error->get_error_message() ) );
		}
	}

	/**
	 * Download the files an item's stored record lists as offloaded and that are missing locally.
	 *
	 * @param int    $media_id Attachment ID.
	 * @param string $provider Provider class holding the files.
	 * @return true|\WP_Error
	 */
	private static function restore_missing_files( int $media_id, string $provider ) {
		$files = self::get_attachment_files( $media_id );
		if ( empty( $files ) ) {
			return new \WP_Error( 'AttachmentFilesMissing', 'The attachment has no known local file path.' );
		}

		// Every size sits next to the original.
		$directory = dirname( $files[0]['relative_path'] );
		$missing   = array();
		foreach ( self::get_offloaded_files( $media_id, $provider::ID ) as $file_name ) {
			$path = self::get_local_destination_path( '.' === $directory ? $file_name : $directory . '/' . $file_name );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			if ( ! is_file( $path ) ) {
				$missing[] = array(
					'key'  => self::get_file_object_key( $media_id, $provider::ID, $file_name ),
					'path' => $path,
				);
			}
		}
		if ( ! empty( $missing ) ) {
			$location = self::get_attachment_location( $media_id, $provider );
			if ( '' === $location['bucket'] ) {
				return new \WP_Error( 'BucketUnavailable', 'The bucket holding this media cannot be reached with the connected account.' );
			}
			foreach ( $provider::download_objects( $location['bucket'], $missing, $location['region'] ) as $error ) {
				if ( null !== $error ) {
					return $error;
				}
			}
		}
		foreach ( $missing as $file ) {
			if ( ! is_file( $file['path'] ) ) {
				return new \WP_Error( 'LocalFileNotSecured', 'The downloaded media file could not be confirmed locally.' );
			}
		}

		if ( self::get_data( $media_id, $provider::ID )[ self::LOCAL_DELETED_FIELD ] ) {
			self::update_meta( $media_id, $provider::ID, array( self::LOCAL_DELETED_FIELD => false ) );
		}

		/**
		 * Fires when all of an offloaded attachment's files are on this server again.
		 *
		 * @since 1.0.0
		 *
		 * @param int $media_id Attachment ID.
		 */
		do_action( 'bilimo_local_files_restored', $media_id );

		return true;
	}

	/**
	 * Bucket and region holding an item's files with a provider, from its stored record.
	 *
	 * @param int    $media_id Attachment ID.
	 * @param string $provider Provider class.
	 * @return array{bucket: string, region: string}
	 */
	private static function get_attachment_location( int $media_id, string $provider ): array {
		return $provider::get_request_location( self::get_data( $media_id, $provider::ID )['service_data'] );
	}

	/**
	 * `update_option_bilimo_settings`: when the provider changes, bring back the items another provider holds.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 * @return void
	 */
	public static function bring_back_on_provider_change( $old_value, $value ): void {
		$old_service = ( (array) $old_value )[ self::SETTING_KEY ][ self::SETTING_SERVICE ] ?? '';
		$new_service = ( (array) $value )[ self::SETTING_KEY ][ self::SETTING_SERVICE ] ?? '';
		if ( $old_service !== $new_service ) {
			self::start_tool( self::DOWNLOAD );
		}
	}

	/**
	 * SQL condition selecting a bulk tool's candidates.
	 *
	 * @param string $tool A key of JOBS.
	 * @return array{sql: string, params: string[]}
	 */
	private static function get_tool_condition( string $tool ): array {
		$any   = self::selected_offloaded_sql();
		$other = self::other_provider_sql();
		if ( self::DELETE === $tool ) {
			return $any;
		}
		if ( self::DELETE_LOCAL === $tool ) {
			$local = self::local_deleted_sql();

			return array(
				'sql'    => "{$any['sql']} AND NOT ({$local['sql']})",
				'params' => array_merge( $any['params'], $local['params'] ),
			);
		}
		if ( self::DOWNLOAD === $tool ) {
			$local = self::local_deleted_sql();

			return array(
				'sql'    => "({$local['sql']} OR {$other['sql']})",
				'params' => array_merge( $local['params'], $other['params'] ),
			);
		}

		$target = self::selected_offloaded_sql( true );

		return array(
			'sql'    => "NOT ({$target['sql']}) AND NOT ({$other['sql']})",
			'params' => array_merge( $target['params'], $other['params'] ),
		);
	}

	/**
	 * SQL condition (on `media.ID`) matching items offloaded by the selected provider.
	 *
	 * @param bool $current_location Only items in the selected location.
	 * @return array{sql: string, params: string[]}
	 */
	private static function selected_offloaded_sql( bool $current_location = false ): array {
		$provider = self::get_selected_provider();

		return self::offloaded_sql( $provider::ID, $current_location ? $provider::get_service_data() : array() );
	}

	/**
	 * SQL condition (on `media.ID`) matching the selected provider's items whose local files were deleted.
	 *
	 * @return array{sql: string, params: string[]}
	 */
	private static function local_deleted_sql(): array {
		$provider = self::get_selected_provider();

		return self::offloaded_sql( $provider::ID, array( self::LOCAL_DELETED_FIELD => true ) );
	}

	/**
	 * SQL condition (on `media.ID`) matching items another provider holds.
	 *
	 * @return array{sql: string, params: string[]}
	 */
	private static function other_provider_sql(): array {
		$provider = self::get_selected_provider();

		return self::other_service_sql( $provider::ID );
	}

	/**
	 * SQL reading attachments that are not in the WordPress trash.
	 *
	 * @param string $select    SELECT list.
	 * @param string $condition WHERE condition.
	 * @param string $tail      SQL after the condition (e.g. ORDER BY and LIMIT).
	 * @return string
	 */
	private static function media_sql( string $select, string $condition, string $tail = '' ): string {
		global $wpdb;

		return "SELECT {$select} FROM {$wpdb->posts} AS media WHERE media.post_type = 'attachment' AND media.post_status <> 'trash' AND {$condition} {$tail}";
	}

	/*
	 * Serving offloaded files.
	 */

	/**
	 * `wp_get_attachment_url`: serve an offloaded file from its provider.
	 *
	 * @param string $url           Attachment URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public static function filter_attachment_url( $url, $attachment_id ) {
		return self::get_delivery_url( $url, (int) $attachment_id );
	}

	/**
	 * `wp_get_attachment_image_src`: serve an offloaded size from its provider.
	 *
	 * @param array|false $image         URL, width, height and whether it is a resized image.
	 * @param int         $attachment_id Attachment ID.
	 * @return array|false
	 */
	public static function filter_attachment_image_src( $image, $attachment_id ) {
		if ( is_array( $image ) && isset( $image[0] ) ) {
			$image[0] = self::get_delivery_url( $image[0], (int) $attachment_id );
		}

		return $image;
	}

	/**
	 * `wp_calculate_image_srcset`: serve offloaded sizes from their provider.
	 *
	 * @param array  $sources       Srcset entries, each with a `url`.
	 * @param array  $size_array    Requested width and height.
	 * @param string $image_src     Image URL.
	 * @param array  $image_meta    Attachment metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @return array
	 */
	public static function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}
		foreach ( $sources as $width => $source ) {
			if ( isset( $source['url'] ) ) {
				$sources[ $width ]['url'] = self::get_delivery_url( $source['url'], (int) $attachment_id );
			}
		}

		return $sources;
	}

	/**
	 * URL a file is delivered from.
	 *
	 * @param mixed $url           Local URL.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed
	 */
	private static function get_delivery_url( $url, int $attachment_id ) {
		if ( self::$suppressed || ! is_string( $url ) ) {
			return $url;
		}

		/**
		 * Filters the URL an attachment file is delivered from. Not applied while local URLs are needed.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url           Local URL of the file (full size or a size variant).
		 * @param int    $attachment_id Attachment ID.
		 */
		$delivery_url = (string) apply_filters( 'bilimo_attachment_delivery_url', $url, $attachment_id );

		return '' !== $delivery_url ? $delivery_url : $url;
	}

	/**
	 * `bilimo_attachment_delivery_url`: serve offloaded files from their own provider (not in REST).
	 *
	 * @param string $url           Local file URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public static function filter_delivery_url( $url, $attachment_id ) {
		if ( ! is_string( $url ) || '' === $url || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! self::is_enabled() ) {
			return $url;
		}

		return self::get_remote_url( $url, (int) $attachment_id, self::get_service( (int) $attachment_id ) );
	}

	/**
	 * Get local URLs, even for offloaded files, until restore() is called.
	 *
	 * @return void
	 */
	private static function suppress(): void {
		self::$suppressed = true;
	}

	/**
	 * Serve offloaded files from their provider again.
	 *
	 * @return void
	 */
	private static function restore(): void {
		self::$suppressed = false;
	}

	/**
	 * Remote URL for a local attachment URL (original or a size) of an item fully offloaded by $service.
	 *
	 * @param string $url           Local attachment URL.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $service       Service identifier.
	 * @return string The remote URL, or $url when the item or that file isn't offloaded.
	 */
	public static function get_remote_url( string $url, int $attachment_id, string $service ): string {
		$provider = self::get_provider( $service );
		$data     = self::get_data( $attachment_id, $service );
		$file     = rawurldecode( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$key      = '' !== $provider && $data[ self::OFFLOADED_FIELD ] ? self::get_file_object_key( $attachment_id, $service, $file ) : '';
		if ( '' === $key ) {
			return $url;
		}

		$remote = $provider::get_object_url( $data['service_data'], $key );

		return '' !== $remote ? $remote : $url;
	}

	/**
	 * Remote URLs of an offloaded attachment's files, from its stored offload meta.
	 *
	 * @param int                   $attachment_id Attachment ID.
	 * @param array<string, string> $local_by_size Size name => local URL (self::get_local_variant_urls()).
	 * @return array<string, string> Size name => remote URL; empty when not offloaded.
	 */
	public static function get_variant_urls( int $attachment_id, array $local_by_size ): array {
		$service = self::get_service( $attachment_id );
		if ( '' === $service ) {
			return array();
		}

		$urls = array();
		foreach ( $local_by_size as $size => $local_url ) {
			$remote = self::get_remote_url( (string) $local_url, $attachment_id, $service );
			if ( $remote !== $local_url ) {
				$urls[ $size ] = $remote;
			}
		}

		return $urls;
	}

	/**
	 * Local URL of an attachment's full file and each size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, string> Size name (`full` for the original) => URL.
	 */
	private static function get_local_variant_urls( int $attachment_id ): array {
		self::suppress();
		try {
			$url = (string) wp_get_attachment_url( $attachment_id );
			if ( '' === $url ) {
				return array();
			}

			$urls     = array( self::ORIGINAL_SIZE => $url );
			$base     = trailingslashit( dirname( $url ) );
			$metadata = wp_get_attachment_metadata( $attachment_id );
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size_name => $size ) {
				if ( ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
					$urls[ (string) $size_name ] = $base . ltrim( $size['file'], '/' );
				}
			}

			return $urls;
		} finally {
			self::restore();
		}
	}

	/*
	 * URL replacement in stored content; attachment IDs are never changed.
	 */

	/**
	 * Point stored post content and postmeta at an attachment's remote files.
	 *
	 * @param int                   $attachment_id    Attachment ID (must be offloaded).
	 * @param array<string, string> $previous_by_size Size name => remote URL in the previous location.
	 * @return int[] Post IDs whose content or meta changed.
	 */
	public static function replace_content_urls_with_remote( int $attachment_id, array $previous_by_size = array() ): array {
		$local  = self::get_local_variant_urls( $attachment_id );
		$remote = self::get_variant_urls( $attachment_id, $local );
		if ( empty( $remote ) ) {
			return array();
		}

		$pairs = array();
		foreach ( array( $local, $previous_by_size ) as $from_by_size ) {
			foreach ( $from_by_size as $size => $from_url ) {
				if ( isset( $remote[ $size ] ) ) {
					$pairs[ (string) $from_url ] = $remote[ $size ];
				}
			}
		}

		return self::replace_attachment_urls( $attachment_id, $pairs );
	}

	/**
	 * Point stored post content and postmeta back at an attachment's local files. Call while it is still offloaded.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[] Post IDs whose content or meta changed.
	 */
	public static function replace_content_urls_with_local( int $attachment_id ): array {
		$local = self::get_local_variant_urls( $attachment_id );
		$pairs = array();
		foreach ( self::get_variant_urls( $attachment_id, $local ) as $size => $remote ) {
			if ( isset( $local[ $size ] ) ) {
				$pairs[ $remote ] = $local[ $size ];
			}
		}

		return self::replace_attachment_urls( $attachment_id, $pairs );
	}

	/**
	 * Replace one attachment's URLs in post content and postmeta.
	 *
	 * @param int                   $attachment_id Attachment whose URLs change.
	 * @param array<string, string> $url_pairs     Old URL => new URL.
	 * @return int[] IDs of the posts changed.
	 */
	private static function replace_attachment_urls( int $attachment_id, array $url_pairs ): array {
		foreach ( $url_pairs as $from => $to ) {
			if ( '' === (string) $from || '' === (string) $to || (string) $from === (string) $to ) {
				unset( $url_pairs[ $from ] );
			}
		}
		if ( ! $attachment_id || ! $url_pairs ) {
			return array();
		}

		$post_ids = array_values( array_unique( array_merge( self::replace_in_posts( $url_pairs ), self::replace_in_meta( $url_pairs ) ) ) );

		/**
		 * Fires after an attachment's URLs were replaced in stored content and postmeta.
		 *
		 * @since 1.0.0
		 *
		 * @param int                   $attachment_id Attachment whose URLs changed.
		 * @param array<string, string> $url_pairs     Old URL => new URL.
		 * @param int[]                 $post_ids      Posts whose content or meta changed.
		 */
		do_action( 'bilimo_attachment_urls_replaced', $attachment_id, $url_pairs, $post_ids );

		return $post_ids;
	}

	/**
	 * Replace URLs in the content of every post, page, synced pattern, template and menu using them.
	 *
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return int[] IDs of the posts changed.
	 */
	private static function replace_in_posts( array $url_pairs ): array {
		global $wpdb;

		$likes      = self::get_url_likes( $url_pairs );
		$post_types = array_values( array_unique( array_merge( get_post_types( array( 'public' => true ) ), array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ) ) ) );
		$types_sql  = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$likes_sql  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$sql        = "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$types_sql}) AND post_status NOT IN ('trash','auto-draft','inherit') AND ({$likes_sql}) ORDER BY ID ASC LIMIT %d";

		$changed = array();
		$last_id = 0;
		do {
			$post_ids = array_map( 'intval', (array) self::query( 'get_col', $sql, array_merge( array( $last_id ), $post_types, $likes, array( self::POST_BATCH ) ) ) );
			foreach ( $post_ids as $post_id ) {
				$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
				$updated = self::replace_in_content( $content, $url_pairs );
				if ( $updated !== $content ) {
					self::save_post_content( $post_id, $updated );
					$changed[] = $post_id;
				}
			}

			// Each batch starts after the last post read, so a post that can't be changed never stops the rest or repeats.
			$previous_id = $last_id;
			$last_id     = $post_ids ? end( $post_ids ) : $last_id;
		} while ( $last_id > $previous_id );

		return $changed;
	}

	/**
	 * Replace URLs in post content, block-aware.
	 *
	 * @param string                $content   Post content.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return string
	 */
	private static function replace_in_content( string $content, array $url_pairs ): string {
		if ( ! has_blocks( $content ) ) {
			return self::replace_urls( $content, $url_pairs );
		}

		$updated = false;
		$blocks  = self::replace_in_blocks( parse_blocks( $content ), $url_pairs, $updated );

		return $updated ? serialize_blocks( $blocks ) : $content;
	}

	/**
	 * Replace URLs in block attributes and HTML, inner blocks included.
	 *
	 * @param array                 $blocks    Blocks from parse_blocks().
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @param bool                  $updated   Set to true when anything changed.
	 * @return array
	 */
	private static function replace_in_blocks( array $blocks, array $url_pairs, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			foreach ( array( 'attrs', 'innerHTML', 'innerContent' ) as $part ) {
				if ( ! empty( $block[ $part ] ) && self::replace_in_value( $block[ $part ], $url_pairs ) ) {
					$updated = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::replace_in_blocks( $block['innerBlocks'], $url_pairs, $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Replace URLs in all post meta.
	 *
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return int[] IDs of the posts whose meta changed.
	 */
	private static function replace_in_meta( array $url_pairs ): array {
		global $wpdb;

		$likes         = self::get_url_likes( $url_pairs );
		$protected     = self::get_protected_meta_keys();
		$protected_sql = implode( ',', array_fill( 0, count( $protected ), '%s' ) );
		$likes_sql     = implode( ' OR ', array_fill( 0, count( $likes ), 'pm.meta_value LIKE %s' ) );
		$sql           = "SELECT pm.meta_id, pm.post_id, pm.meta_value
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_id > %d
				AND pm.meta_key NOT IN ({$protected_sql})
				AND p.post_type <> 'revision'
				AND p.post_status NOT IN ('trash','auto-draft')
				AND ({$likes_sql})
			ORDER BY pm.meta_id ASC
			LIMIT %d";

		$changed = array();
		$last_id = 0;
		do {
			$rows        = (array) self::query( 'get_results', $sql, array_merge( array( $last_id ), $protected, $likes, array( self::META_BATCH ) ) );
			$previous_id = $last_id;
			foreach ( $rows as $row ) {
				$last_id = (int) $row->meta_id;
				$value   = is_serialized( $row->meta_value ) ? Utils::unserialize_data( $row->meta_value ) : $row->meta_value;
				// Null: broken data or an object, which can't be saved back safely.
				if ( null !== $value && self::replace_in_value( $value, $url_pairs ) ) {
					// By meta ID, so other rows with the same key keep their own value.
					update_metadata_by_mid( 'post', $last_id, $value );
					$changed[] = (int) $row->post_id;
				}
			}
		} while ( $last_id > $previous_id );

		return $changed;
	}

	/**
	 * SQL LIKE patterns matching any of the URLs.
	 *
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return string[]
	 */
	private static function get_url_likes( array $url_pairs ): array {
		global $wpdb;

		$likes = array();
		foreach ( array_keys( $url_pairs ) as $url ) {
			$likes[] = '%' . $wpdb->esc_like( (string) $url ) . '%';
		}

		return $likes;
	}

	/**
	 * Replace URLs in every string of a value.
	 *
	 * @param mixed                 $value     Value, changed in place.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return bool Whether anything changed.
	 */
	private static function replace_in_value( &$value, array $url_pairs ): bool {
		$changed = false;
		if ( is_array( $value ) ) {
			foreach ( $value as &$item ) {
				$changed = self::replace_in_value( $item, $url_pairs ) || $changed;
			}
		} elseif ( is_string( $value ) ) {
			$new     = self::replace_urls( $value, $url_pairs );
			$changed = $new !== $value;
			$value   = $new;
		}

		return $changed;
	}

	/**
	 * Replace old URL => new URL pairs in a string, longest old URL first so a
	 * full-size URL never clobbers the start of a size variant URL.
	 *
	 * @param string                $content Content.
	 * @param array<string, string> $pairs   Old URL => new URL.
	 * @return string
	 */
	private static function replace_urls( string $content, array $pairs ): string {
		if ( empty( $pairs ) || '' === $content ) {
			return $content;
		}

		uksort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( (string) $b ) <=> strlen( (string) $a );
			}
		);

		return str_replace( array_keys( $pairs ), array_values( $pairs ), $content );
	}

	/**
	 * Post meta keys that replacement never changes: WordPress's attachment records and the offload record.
	 *
	 * @return string[]
	 */
	private static function get_protected_meta_keys(): array {
		/**
		 * Filters the post meta keys that URL replacement never changes.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		$keys = apply_filters( 'bilimo_protected_meta_keys', array( '_wp_attached_file', '_wp_attachment_metadata', self::META_KEY ) );

		return array_values( array_unique( array_filter( array_map( 'strval', (array) $keys ), 'strlen' ) ) );
	}

	/**
	 * Save a post's content without creating a revision or changing its modified date.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content New content.
	 * @return void
	 */
	private static function save_post_content( int $post_id, string $content ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_update_post() would add a revision, change the modified date and run save_post for every post; the cache is cleaned below.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * Prepare and run a query built from this class's own SQL fragments.
	 *
	 * @param string $method wpdb method: get_var, get_col, get_row or get_results.
	 * @param string $sql    SQL with a placeholder for every value.
	 * @param array  $params Placeholder values, in order.
	 * @return mixed
	 */
	private static function query( string $method, string $sql, array $params ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared here: $sql holds only fixed fragments and table names, and every value is a placeholder.
		return $wpdb->$method( $wpdb->prepare( $sql, $params ) );
	}

	/*
	 * Bili Plugins Media Dedupler integration.
	 */

	/**
	 * `bilimd_attachment_variant_url_sets`: content may reference an offloaded item by its remote URLs too.
	 *
	 * @param array $sets          List of size name => URL maps.
	 * @param int   $attachment_id Attachment ID.
	 * @param array $local_by_size Size name => local URL.
	 * @return array
	 */
	public static function filter_variant_url_sets( $sets, $attachment_id, $local_by_size ) {
		$remote = self::get_variant_urls( (int) $attachment_id, (array) $local_by_size );
		if ( ! empty( $remote ) ) {
			$sets   = (array) $sets;
			$sets[] = $remote;
		}

		return $sets;
	}

	/**
	 * `bilimd_attachment_stored_variant_urls`: content pointed at an offloaded item gets its remote URLs.
	 *
	 * @param array $urls_by_size  Size name => URL.
	 * @param int   $attachment_id Attachment ID.
	 * @param array $local_by_size Size name => local URL.
	 * @return array
	 */
	public static function filter_stored_variant_urls( $urls_by_size, $attachment_id, $local_by_size ) {
		$remote = self::get_variant_urls( (int) $attachment_id, (array) $local_by_size );

		return ! empty( $remote ) ? array_merge( (array) $urls_by_size, $remote ) : $urls_by_size;
	}

	/**
	 * `bilimd_protected_meta_keys`: URL replacement never rewrites the offload meta.
	 *
	 * @param string[] $keys Meta keys.
	 * @return string[]
	 */
	public static function filter_protected_meta_keys( $keys ) {
		$keys   = (array) $keys;
		$keys[] = self::META_KEY;

		return $keys;
	}

	/*
	 * REST routes, all POST so their responses are never cached.
	 */

	/**
	 * Register the routes; every one needs Utils::CAPABILITY.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$text    = array(
			'type'              => 'string',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		);
		$service = array( 'service' => $text );

		self::register_route( '/offload/test-connection', 'rest_test_connection', $service );
		self::register_route( '/offload/buckets/list', 'rest_list_buckets', $service );
		self::register_route(
			'/offload/buckets',
			'rest_create_bucket',
			array(
				'service' => $text,
				'bucket'  => $text,
				'region'  => $text,
			)
		);
		self::register_route( '/offload/public-access', 'rest_enable_public_access', $service );
		self::register_route( '/offload/delivery-check', 'rest_check_delivery', $service );
		self::register_route( '/offload/status', 'rest_get_status' );
		self::register_route( '/offload/tools/(?P<tool>offload|download|delete|delete_local)/start', 'rest_start_tool' );
		self::register_route( '/offload/counts', 'rest_get_counts' );
		self::register_route( '/settings/get', 'rest_get_settings' );
		self::register_route(
			'/settings',
			'rest_update_settings',
			array(
				self::SETTING_ENABLED => array(
					'type'              => 'boolean',
					'validate_callback' => 'rest_validate_request_arg',
					'sanitize_callback' => 'rest_sanitize_boolean',
				),
				self::SETTING_KEY     => array(
					'type'              => 'object',
					'validate_callback' => 'rest_validate_request_arg',
				),
			)
		);
	}

	/**
	 * Register one route.
	 *
	 * @param string $route    Route.
	 * @param string $callback Method of this class answering it.
	 * @param array  $args     Accepted arguments.
	 * @return void
	 */
	private static function register_route( string $route, string $callback, array $args = array() ): void {
		register_rest_route(
			self::REST_NAMESPACE,
			$route,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, $callback ),
				'permission_callback' => array( Utils::class, 'check_permission' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * The provider named by the request's `service` (the panel shown), else the selected one.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string Provider class.
	 */
	private static function get_requested_provider( \WP_REST_Request $request ): string {
		$provider = self::get_provider( (string) ( $request['service'] ?? '' ) );

		return '' !== $provider ? $provider : self::get_selected_provider();
	}

	/**
	 * A provider's result as a REST response, or its error as a REST error.
	 *
	 * @param mixed $result Data or WP_Error.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function respond( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return new \WP_REST_Response( $result );
		}

		$code = (string) $result->get_error_code();

		return new \WP_Error(
			'bilimo_offload_' . strtolower( $code ),
			$result->get_error_message(),
			array(
				'status'     => 400,
				'error_code' => $code,
			)
		);
	}

	/**
	 * Save the connection fields sent with the request and test them; fields that fail are not kept.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_test_connection( \WP_REST_Request $request ) {
		$previous = Utils::get_offload_setting();
		$provider = self::get_requested_provider( $request );
		$fields   = array_filter( (array) $request->get_json_params(), 'is_scalar' );

		$extra  = $provider::save_connection_fields( $fields );
		$result = is_wp_error( $extra ) ? $extra : $provider::test_connection();
		if ( is_wp_error( $result ) ) {
			// Fields that fail never replace fields that work.
			Utils::update_setting( self::SETTING_KEY, $previous );
			return self::respond( $result );
		}

		return self::respond( array_merge( $result, $extra ) );
	}

	/**
	 * List the buckets the provider's credentials can access.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_list_buckets( \WP_REST_Request $request ) {
		$provider = self::get_requested_provider( $request );

		return self::respond( $provider::list_buckets() );
	}

	/**
	 * Create a bucket.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_create_bucket( \WP_REST_Request $request ) {
		$bucket = trim( (string) ( $request['bucket'] ?? '' ) );
		$region = trim( (string) ( $request['region'] ?? '' ) );
		if ( '' === $bucket || '' === $region ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Bucket name and region are required.', 'bili-media-offload' ), array( 'status' => 400 ) );
		}
		$provider = self::get_requested_provider( $request );

		return self::respond( $provider::create_bucket( $bucket, $region ) );
	}

	/**
	 * Make the provider's bucket publicly readable, when the provider can.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_enable_public_access( \WP_REST_Request $request ) {
		$provider = self::get_requested_provider( $request );
		if ( ! is_callable( array( $provider, 'enable_public_access' ) ) ) {
			/* translators: %s: offload provider name. */
			return self::respond( new \WP_Error( 'NotSupported', sprintf( __( '%s cannot make the bucket public from here.', 'bili-media-offload' ), $provider::get_name() ) ) );
		}

		return self::respond( $provider::enable_public_access() );
	}

	/**
	 * Check whether offloaded media in the provider's bucket can be served publicly.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_check_delivery( \WP_REST_Request $request ) {
		return self::respond( self::check_delivery( self::get_requested_provider( $request ) ) );
	}

	/**
	 * Status of every bulk tool in one response.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_get_status() {
		return self::respond( self::get_status() );
	}

	/**
	 * Start a bulk tool.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_start_tool( \WP_REST_Request $request ) {
		$status = self::start_tool( (string) $request['tool'] );
		if ( false === $status ) {
			return new \WP_Error( 'bilimo_offload_not_configured', __( 'Connect the offload provider and choose a bucket first.', 'bili-media-offload' ), array( 'status' => 400 ) );
		}

		$conflict = array( 'status' => 409 );
		switch ( $status['error'] ?? '' ) {
			case '':
				return self::respond( $status );
			case 'other_provider':
				return new \WP_Error( 'bilimo_offload_bringing_back', __( 'Files are being brought back from the previous provider. You can offload once that is done.', 'bili-media-offload' ), $conflict );
			case 'not_deliverable':
				return new \WP_Error( 'bilimo_offload_not_deliverable', __( 'The bucket cannot serve offloaded media publicly, so local files were not deleted.', 'bili-media-offload' ), $conflict );
			default:
				return new \WP_Error( 'bilimo_offload_busy', __( 'Another offload bulk job is already running. Wait for it to finish first.', 'bili-media-offload' ), $conflict );
		}
	}

	/**
	 * Count of items offloaded by each provider.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_get_counts() {
		return self::respond( (object) self::get_offloaded_counts() );
	}

	/**
	 * Every setting, without credentials.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_get_settings() {
		return self::respond( self::get_client_settings() );
	}

	/**
	 * Save the settings sent; unknown keys are ignored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_update_settings( \WP_REST_Request $request ) {
		if ( null !== $request[ self::SETTING_ENABLED ] ) {
			Utils::update_setting( self::SETTING_ENABLED, (bool) $request[ self::SETTING_ENABLED ] );
		}
		if ( null !== $request[ self::SETTING_KEY ] ) {
			self::save_setting_from_form( (array) $request[ self::SETTING_KEY ] );
		}

		return self::respond(
			array(
				'success'  => true,
				'settings' => self::get_client_settings(),
			)
		);
	}

	/*
	 * WP-CLI commands.
	 */

	/**
	 * Register each `wp bili-offload` command.
	 *
	 * @return void
	 */
	public static function register_commands(): void {
		$commands = array(
			'offload'           => 'cli_offload',
			'restore-offloaded' => 'cli_restore_offloaded',
			'delete-offloaded'  => 'cli_delete_offloaded',
			'delete-local'      => 'cli_delete_local',
			'config'            => 'cli_config',
		);
		foreach ( $commands as $command => $method ) {
			\WP_CLI::add_command( 'bili-offload ' . $command, array( self::class, $method ) );
		}
	}

	/**
	 * Offload all media that is not yet in the selected bucket.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-offload offload
	 *
	 * @return void
	 */
	public static function cli_offload(): void {
		if ( false === self::check_delivery()['deliverable'] ) {
			\WP_CLI::error( 'Offloaded media cannot be delivered because the bucket is not publicly readable.' );
		}

		$eligible = self::get_status()[ self::OFFLOAD ]['eligible_count'];
		$failed   = self::cli_run_tool( self::OFFLOAD, 'Offloading media' )['eligible_count'];

		if ( $failed ) {
			\WP_CLI::warning( sprintf( '%d media files could not be offloaded.', $failed ) );
		}

		\WP_CLI::success( sprintf( 'Offloaded %d media files.', max( 0, $eligible - $failed ) ) );
	}

	/**
	 * Download missing local files of all offloaded media. The media stays offloaded.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-offload restore-offloaded
	 *
	 * @return void
	 */
	public static function cli_restore_offloaded(): void {
		$total = self::get_status()[ self::DOWNLOAD ]['eligible_count'];
		if ( ! $total ) {
			\WP_CLI::success( 'Nothing to restore: the local files of all offloaded media are on this server.' );
			return;
		}

		// Restored media stays offloaded, so failures are counted from the queue.
		$group  = self::JOBS[ self::DOWNLOAD ]['group'];
		$before = Utils::count_tasks( $group, \ActionScheduler_Store::STATUS_FAILED );
		self::cli_run_tool( self::DOWNLOAD, 'Restoring files' );
		$failed = max( 0, Utils::count_tasks( $group, \ActionScheduler_Store::STATUS_FAILED ) - $before );

		if ( $failed ) {
			\WP_CLI::warning( sprintf( '%d media files could not be restored.', $failed ) );
		}

		\WP_CLI::success( sprintf( 'Local files are in place for %d offloaded media files.', $total - $failed ) );
	}

	/**
	 * Delete all offloaded files from cloud storage. Missing local files are restored first.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-offload delete-offloaded
	 *     wp bili-offload delete-offloaded --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_delete_offloaded( array $args, array $assoc_args ): void {
		$total = self::get_status()[ self::DELETE ]['eligible_count'];
		if ( ! $total ) {
			\WP_CLI::success( 'No offloaded media found.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will delete the offloaded files of %d media files from your cloud storage after securing local copies. Make sure to take a BACKUP first. Are you sure you want to proceed?', $total ), $assoc_args );
		$failed = self::cli_run_tool( self::DELETE, 'Deleting offloaded files' )['eligible_count'];

		if ( $failed ) {
			\WP_CLI::warning( sprintf( '%d media files could not be deleted from cloud storage.', $failed ) );
		}

		\WP_CLI::success( sprintf( 'Deleted %d media files from cloud storage.', max( 0, $total - $failed ) ) );
	}

	/**
	 * Delete the local files of all offloaded media.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-offload delete-local
	 *     wp bili-offload delete-local --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_delete_local( array $args, array $assoc_args ): void {
		$total = self::get_status()[ self::DELETE_LOCAL ]['eligible_count'];
		if ( ! $total ) {
			\WP_CLI::success( 'No offloaded media found.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will delete the local files of %d offloaded media files from this server. Make sure to take a BACKUP first. Are you sure you want to proceed?', $total ), $assoc_args );
		self::cli_run_tool( self::DELETE_LOCAL, 'Deleting local files' );

		\WP_CLI::success( sprintf( 'Deleted the local files of %d offloaded media files.', $total ) );
	}

	/**
	 * Show the plugin settings, or change the ones given.
	 *
	 * ## OPTIONS
	 *
	 * [--offload=<boolean>]
	 * : Offload media to cloud storage.
	 * ---
	 * options:
	 *   - "true"
	 *   - "false"
	 * ---
	 *
	 * [--service=<service>]
	 * : Offload service.
	 * ---
	 * options:
	 *   - s3
	 *   - r2
	 * ---
	 *
	 * [--bucket[=<bucket>]]
	 * : Existing bucket of the offload service. Leave out the name to choose from a list. Its region is found automatically. For Cloudflare R2, connect the API token in the settings page (or set BILIMO_R2_API_TOKEN in wp-config.php) first; the bucket's public URL is looked up when it is set.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt when changing the bucket.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-offload config
	 *     wp bili-offload config --offload=true --service=s3 --bucket=my-bucket
	 *     wp bili-offload config --bucket
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_config( array $args, array $assoc_args ): void {
		$service = (string) ( $assoc_args['service'] ?? '' );
		if ( ! array_intersect_key( $assoc_args, array_flip( array( 'offload', 'service', 'bucket' ) ) ) ) {
			\WP_CLI::line( (string) wp_json_encode( self::get_client_settings(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		if ( isset( $assoc_args['bucket'] ) ) {
			// The service given with the bucket, else the selected one.
			$provider = self::get_provider( $service );
			self::cli_set_bucket( '' !== $provider ? $provider : self::get_selected_provider(), $assoc_args['bucket'], isset( $assoc_args['yes'] ) );
		}
		if ( isset( $assoc_args['offload'] ) ) {
			Utils::update_setting( self::SETTING_ENABLED, 'true' === $assoc_args['offload'] );
		}
		if ( '' !== $service ) {
			self::save_setting_from_form( array_merge( Utils::get_offload_setting(), array( self::SETTING_SERVICE => $service ) ) );
		}

		\WP_CLI::success( 'Settings saved.' );
	}

	/**
	 * Select a provider's bucket, after checking that it exists.
	 *
	 * @param string      $provider Provider class.
	 * @param string|true $bucket   Bucket name; true to choose from a list.
	 * @param bool        $yes      Whether to skip the confirmation.
	 * @return void
	 */
	private static function cli_set_bucket( string $provider, $bucket, bool $yes ): void {
		$current = $provider::get_service_data()['bucket'];
		$buckets = $provider::list_buckets();
		if ( is_wp_error( $buckets ) ) {
			\WP_CLI::error( $buckets->get_error_message() );
		}
		$regions = wp_list_pluck( $buckets, 'region', 'name' );
		if ( ! $regions ) {
			\WP_CLI::error( sprintf( 'No buckets were found in your %s account.', $provider::get_name() ) );
		}
		if ( true === $bucket ) {
			$bucket = \cli\menu( array_combine( array_keys( $regions ), array_keys( $regions ) ), $current, 'Select a bucket' );
		}
		if ( ! isset( $regions[ $bucket ] ) ) {
			\WP_CLI::error( sprintf( "Bucket '%s' was not found in your %s account.", $bucket, $provider::get_name() ) );
		}
		if ( false !== strpos( $bucket, '.' ) ) {
			\WP_CLI::warning( 'Bucket names with dots (.) are not supported, as their files cannot be served over HTTPS.' );
		}
		if ( $current && $current !== $bucket ) {
			\WP_CLI::log( 'You can use the "Download Files to Server" tool to bring local copies back before switching, but this is not required. Offloaded media stays in its current bucket until Offload Media moves it to the new bucket. Files in the old bucket are not deleted. After switching, run Offload Media to offload your media to the new bucket.' );
			\WP_CLI::confirm( sprintf( "Change bucket from '%s' to '%s'?", $current, $bucket ), array( 'yes' => $yes ) );
		}

		$saved = $provider::save_connection_fields(
			array(
				'bucket' => $bucket,
				'region' => $regions[ $bucket ],
			)
		);
		if ( is_wp_error( $saved ) ) {
			\WP_CLI::error( $saved->get_error_message() );
		}
	}

	/**
	 * Start a bulk offload tool and process its queue until it is empty.
	 *
	 * @param string $tool  A key of JOBS.
	 * @param string $label Progress bar label.
	 * @return array The tool's final status.
	 */
	private static function cli_run_tool( string $tool, string $label ): array {
		$status = self::start_tool( $tool );
		if ( ! $status ) {
			\WP_CLI::error( 'Turn on offloading, select a bucket and connect the offload service first. See `wp help bili-offload config`.' );
		}
		if ( 'other_provider' === ( $status['error'] ?? '' ) ) {
			\WP_CLI::error( 'Files are being brought back from the previous provider. Run `wp bili-offload restore-offloaded` if it stopped, then offload again.' );
		}
		if ( 'not_deliverable' === ( $status['error'] ?? '' ) ) {
			\WP_CLI::error( 'Offloaded media cannot be delivered because the bucket is not publicly readable, so local files were not deleted.' );
		}
		if ( isset( $status['error'] ) ) {
			\WP_CLI::error( 'Another offload bulk job is already running. Wait for it to finish first.' );
		}

		$store   = \ActionScheduler::store();
		$pending = $status[ $tool ]['in_queue'];
		$bar     = \WP_CLI\Utils\make_progress_bar( $label, $pending );

		while ( $pending ) {
			$claim = $store->stake_claim( 10, null, array(), self::JOBS[ $tool ]['group'] );
			foreach ( $claim->get_actions() as $action_id ) {
				\ActionScheduler::runner()->process_action( $action_id, 'WP CLI' );
			}
			$store->release_claim( $claim );

			// The web queue holds the remaining items: wait for it, and clear items it abandoned.
			if ( ! $claim->get_actions() ) {
				sleep( 1 );
				( new \ActionScheduler_QueueCleaner() )->clean();
			}

			$previous = $pending;
			$status   = self::get_status();
			$pending  = $status[ $tool ]['in_queue'];
			$bar->tick( $previous - $pending );
			wp_cache_flush_runtime();
		}

		$bar->finish();

		return $status[ $tool ];
	}
}
