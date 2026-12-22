<?php
/**
 * Amazon S3 provider.
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offloads media to an Amazon S3 bucket.
 */
class Amazon_S3 {

	/**
	 * Offload provider identifier.
	 */
	const ID = 's3';

	/**
	 * Region of the global endpoint, used to sign bucket-less requests.
	 */
	const DEFAULT_REGION = 'us-east-1';

	/**
	 * AWS commercial regions (China and GovCloud use other endpoints): slug => name.
	 */
	const REGIONS = array(
		'us-east-1'      => 'US East (N. Virginia)',
		'us-east-2'      => 'US East (Ohio)',
		'us-west-1'      => 'US West (N. California)',
		'us-west-2'      => 'US West (Oregon)',
		'ca-central-1'   => 'Canada (Central)',
		'ca-west-1'      => 'Canada West (Calgary)',
		'mx-central-1'   => 'Mexico (Central)',
		'sa-east-1'      => 'South America (São Paulo)',
		'eu-central-1'   => 'Europe (Frankfurt)',
		'eu-central-2'   => 'Europe (Zurich)',
		'eu-west-1'      => 'Europe (Ireland)',
		'eu-west-2'      => 'Europe (London)',
		'eu-west-3'      => 'Europe (Paris)',
		'eu-south-1'     => 'Europe (Milan)',
		'eu-south-2'     => 'Europe (Spain)',
		'eu-north-1'     => 'Europe (Stockholm)',
		'af-south-1'     => 'Africa (Cape Town)',
		'il-central-1'   => 'Israel (Tel Aviv)',
		'me-south-1'     => 'Middle East (Bahrain)',
		'me-central-1'   => 'Middle East (UAE)',
		'ap-east-1'      => 'Asia Pacific (Hong Kong)',
		'ap-east-2'      => 'Asia Pacific (Taipei)',
		'ap-south-1'     => 'Asia Pacific (Mumbai)',
		'ap-south-2'     => 'Asia Pacific (Hyderabad)',
		'ap-northeast-1' => 'Asia Pacific (Tokyo)',
		'ap-northeast-2' => 'Asia Pacific (Seoul)',
		'ap-northeast-3' => 'Asia Pacific (Osaka)',
		'ap-southeast-1' => 'Asia Pacific (Singapore)',
		'ap-southeast-2' => 'Asia Pacific (Sydney)',
		'ap-southeast-3' => 'Asia Pacific (Jakarta)',
		'ap-southeast-4' => 'Asia Pacific (Melbourne)',
		'ap-southeast-5' => 'Asia Pacific (Malaysia)',
		'ap-southeast-6' => 'Asia Pacific (New Zealand)',
		'ap-southeast-7' => 'Asia Pacific (Thailand)',
	);

	/**
	 * Setting field: the selected bucket.
	 */
	const SETTING_BUCKET = 'bucket';

	/**
	 * Setting field: the bucket's region; '' when the provider has none.
	 */
	const SETTING_REGION = 'region';

	/**
	 * Setting field: the access key ID (when not in wp-config.php).
	 */
	const SETTING_ACCESS_KEY_ID = 'aws_access_key_id';

	/**
	 * Setting field: the secret access key (when not in wp-config.php).
	 */
	const SETTING_SECRET_ACCESS_KEY = 'aws_secret_access_key';

	/**
	 * WP-config.php constant for the access key ID.
	 */
	const CONFIG_ACCESS_KEY_ID = 'BILIMO_AWS_ACCESS_KEY_ID';

	/**
	 * WP-config.php constant for the secret access key.
	 */
	const CONFIG_SECRET_ACCESS_KEY = 'BILIMO_AWS_SECRET_ACCESS_KEY';

	/**
	 * Setting field: a keyed hash of the credentials that last connected.
	 */
	const SETTING_VERIFIED_CREDENTIALS = 'verified_credentials';

	/**
	 * Server-owned offload_setting fields: never sent to the browser, never saved from the settings form.
	 */
	const SERVER_FIELDS = array( self::SETTING_ACCESS_KEY_ID, self::SETTING_SECRET_ACCESS_KEY, self::SETTING_VERIFIED_CREDENTIALS );

	/**
	 * Fields the settings form saves.
	 */
	const FORM_FIELDS = array( self::SETTING_BUCKET, self::SETTING_REGION );

	/**
	 * Provider name shown to users.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return __( 'Amazon S3', 'bili-media-offload' );
	}

	/**
	 * Whether S3 is selected with a bucket and a region saved; credentials aren't needed to serve.
	 *
	 * @return bool
	 */
	public static function can_serve(): bool {
		$location = self::get_service_data();

		return Offload::is_service_active( self::ID ) && '' !== $location['bucket'] && '' !== $location['region'];
	}

	/**
	 * S3's `service_data`: the selected bucket and its region.
	 *
	 * @return array{bucket: string, region: string}
	 */
	public static function get_service_data(): array {
		return array(
			'bucket' => Utils::get_setting_field( self::SETTING_BUCKET ),
			'region' => Utils::get_setting_field( self::SETTING_REGION ),
		);
	}

	/**
	 * Bucket and signing region for requests on an item, from its `service_data`.
	 *
	 * @param array $service_data Location stored in the item's offload meta.
	 * @return array{bucket: string, region: string}
	 */
	public static function get_request_location( array $service_data ): array {
		return array(
			'bucket' => trim( (string) ( $service_data['bucket'] ?? '' ) ),
			'region' => trim( (string) ( $service_data['region'] ?? '' ) ),
		);
	}

	/**
	 * Public URL of an object in a bucket.
	 *
	 * @param array  $service_data `bucket` and `region`.
	 * @param string $key          Object key.
	 * @return string Empty when bucket or region is missing.
	 */
	public static function get_object_url( array $service_data, string $key ): string {
		$location = self::get_request_location( $service_data );
		if ( '' === $location['bucket'] || '' === $location['region'] ) {
			return '';
		}

		return 'https://' . $location['bucket'] . '.' . self::get_host( $location['region'] ) . Utils::canonical_uri( $key );
	}

	/**
	 * Get configured AWS credentials and their source.
	 *
	 * @return array{access_key_id: string, secret_access_key: string, source: string}|null
	 */
	public static function get_credentials(): ?array {
		if ( self::has_config_credentials() ) {
			return array(
				'access_key_id'     => (string) constant( self::CONFIG_ACCESS_KEY_ID ),
				'secret_access_key' => (string) constant( self::CONFIG_SECRET_ACCESS_KEY ),
				'source'            => 'wp-config',
			);
		}

		$access_key_id     = Utils::get_setting_field( self::SETTING_ACCESS_KEY_ID );
		$secret_access_key = Utils::get_setting_field( self::SETTING_SECRET_ACCESS_KEY );
		if ( '' === $access_key_id || '' === $secret_access_key ) {
			return null;
		}

		return array(
			'access_key_id'     => $access_key_id,
			'secret_access_key' => $secret_access_key,
			'source'            => 'settings',
		);
	}

	/**
	 * Whether both credential constants are defined and non-empty.
	 *
	 * @return bool
	 */
	public static function has_config_credentials(): bool {
		return defined( self::CONFIG_ACCESS_KEY_ID )
			&& defined( self::CONFIG_SECRET_ACCESS_KEY )
			&& '' !== trim( (string) constant( self::CONFIG_ACCESS_KEY_ID ) )
			&& '' !== trim( (string) constant( self::CONFIG_SECRET_ACCESS_KEY ) );
	}

	/**
	 * Save the connection fields sent to the connect route (keys, bucket and region).
	 *
	 * @param array $body Request body.
	 * @return array Values to add to the connect response.
	 */
	public static function save_connection_fields( array $body ): array {
		$access_key_id     = sanitize_text_field( (string) ( $body['access_key_id'] ?? '' ) );
		$secret_access_key = sanitize_text_field( (string) ( $body['secret_access_key'] ?? '' ) );
		if ( '' !== $access_key_id && '' !== $secret_access_key && ! self::has_config_credentials() ) {
			Utils::update_setting_fields(
				array(
					self::SETTING_ACCESS_KEY_ID     => $access_key_id,
					self::SETTING_SECRET_ACCESS_KEY => $secret_access_key,
				)
			);
		}
		if ( isset( $body['bucket'], $body['region'] ) ) {
			Utils::update_setting_fields(
				array(
					self::SETTING_BUCKET => sanitize_text_field( (string) $body['bucket'] ),
					self::SETTING_REGION => sanitize_text_field( (string) $body['region'] ),
				)
			);
		}

		return array();
	}

	/**
	 * Whether the current credentials already connected (and weren't rejected since).
	 *
	 * @return bool
	 */
	public static function is_connection_verified(): bool {
		return Utils::is_connection_verified( self::class );
	}

	/**
	 * Verify the credentials with ListBuckets; skipped when they already connected.
	 *
	 * @return array{success: bool}|\WP_Error
	 */
	public static function test_connection() {
		return Utils::test_connection( self::class );
	}

	/**
	 * Buckets the credentials can access.
	 *
	 * @return array<int, array{name: string, region: string}>|\WP_Error
	 */
	public static function list_buckets() {
		// With max-buckets, AWS returns each bucket's region too.
		return Utils::list_buckets( self::class, array( 'max-buckets' => '10000' ) );
	}

	/**
	 * Create a bucket.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $region Region slug.
	 * @return array{success: bool, bucket: string, region: string}|\WP_Error
	 */
	public static function create_bucket( string $bucket, string $region ) {
		return Utils::create_bucket( self::class, $bucket, $region );
	}

	/**
	 * Upload local files to a bucket.
	 *
	 * @param string $bucket Bucket name.
	 * @param array  $files  Per file: `key`, `path`, `type`.
	 * @param string $region Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null>
	 */
	public static function put_objects( string $bucket, array $files, string $region = '' ): array {
		return Utils::put_objects( self::class, $bucket, $files, $region );
	}

	/**
	 * Download objects to local files.
	 *
	 * @param string $bucket Bucket name.
	 * @param array  $files  Per file: `key`, `path`.
	 * @param string $region Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null>
	 */
	public static function download_objects( string $bucket, array $files, string $region = '' ): array {
		return Utils::download_objects( self::class, $bucket, $files, $region );
	}

	/**
	 * Delete objects from a bucket.
	 *
	 * @param string   $bucket Bucket name.
	 * @param string[] $keys   Object keys.
	 * @param string   $region Region; '' looks it up.
	 * @return array<int|string, \WP_Error|null>
	 */
	public static function delete_objects( string $bucket, array $keys, string $region = '' ): array {
		return Utils::delete_objects( self::class, $bucket, $keys, $region );
	}

	/**
	 * Whether an object exists in a bucket.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $key    Object key.
	 * @param string $region Region; '' looks it up.
	 * @return bool|\WP_Error
	 */
	public static function head_object( string $bucket, string $key, string $region = '' ) {
		return Utils::head_object( self::class, $bucket, $key, $region );
	}

	/**
	 * Whether a bucket is publicly readable, from its Block Public Access setting and GetBucketPolicyStatus.
	 *
	 * @param string $bucket S3 bucket name.
	 * @param string $region AWS region.
	 * @return bool|null True/false when known, null when the credentials cannot read the bucket's policy status.
	 */
	public static function is_bucket_public( string $bucket, string $region ): ?bool {
		$uri = '/' . rawurlencode( $bucket );

		$block = Utils::parse_xml( self::class, Utils::signed_request( self::class, 'GET', $uri, array( 'publicAccessBlock' => '' ), '', $region ) );
		if ( is_wp_error( $block ) ) {
			if ( 'NoSuchPublicAccessBlockConfiguration' !== $block->get_error_code() ) {
				return null;
			}
		} elseif ( 'true' === strtolower( trim( (string) $block->RestrictPublicBuckets ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- AWS XML tag name.
			return false;
		}

		$status = Utils::parse_xml( self::class, Utils::signed_request( self::class, 'GET', $uri, array( 'policyStatus' => '' ), '', $region ) );
		if ( is_wp_error( $status ) ) {
			// No bucket policy at all means nothing grants public read.
			return 'NoSuchBucketPolicy' === $status->get_error_code() ? false : null;
		}

		return 'true' === strtolower( trim( (string) $status->IsPublic ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- AWS XML tag name.
	}

	/**
	 * Get a bucket's region through the global S3 endpoint.
	 *
	 * @param string $bucket Bucket name.
	 * @return string|\WP_Error AWS region.
	 */
	public static function get_bucket_region( string $bucket ) {
		$xml = Utils::parse_xml( self::class, Utils::signed_request( self::class, 'GET', '/' . rawurlencode( $bucket ), array( 'location' => '' ), '', self::DEFAULT_REGION ) );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}

		// The response's root element is <LocationConstraint> itself.
		$region = trim( (string) $xml );

		if ( '' === $region || 'EU' === $region ) {
			return '' === $region ? self::DEFAULT_REGION : 'eu-west-1';
		}

		return $region;
	}

	/**
	 * Get the S3 host of a region.
	 *
	 * @param string $region AWS region.
	 * @return string
	 */
	public static function get_host( string $region ): string {
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Host of the S3 storage API the user connects to; no scripts or styles are loaded from it.
		return self::DEFAULT_REGION === $region ? 's3.amazonaws.com' : 's3.' . rawurlencode( $region ) . '.amazonaws.com';
	}
}
