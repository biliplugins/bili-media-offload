<?php
/**
 * Cloudflare R2 provider.
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offloads media to a Cloudflare R2 bucket.
 */
class Cloudflare_R2 {

	/**
	 * Offload provider identifier.
	 */
	const ID = 'r2';

	/**
	 * R2's only signing region.
	 */
	const DEFAULT_REGION = 'auto';

	/**
	 * R2 places buckets itself: slug => name.
	 */
	const REGIONS = array( self::DEFAULT_REGION => 'Automatic' );

	/**
	 * Cloudflare REST API base URL.
	 */
	const API_URL = 'https://api.cloudflare.com/client/v4';

	/**
	 * Setting field: the API token (when not in wp-config.php).
	 */
	const SETTING_API_TOKEN = 'r2_api_token';

	/**
	 * Setting field: the token's ID, used as the S3 access key ID.
	 */
	const SETTING_ACCESS_KEY_ID = 'r2_access_key_id';

	/**
	 * Setting field: a keyed hash of the credentials that last connected.
	 */
	const SETTING_VERIFIED_CREDENTIALS = 'r2_verified_credentials';

	/**
	 * Setting field: the token's Cloudflare account ID.
	 */
	const SETTING_ACCOUNT_ID = 'r2_account_id';

	/**
	 * Setting field: the selected bucket.
	 */
	const SETTING_BUCKET = 'r2_bucket';

	/**
	 * Setting field: the bucket's public URL.
	 */
	const SETTING_PUBLIC_URL = 'r2_public_url';

	/**
	 * Setting field: the public URL that last passed the delivery check.
	 */
	const SETTING_DELIVERY_VERIFIED = 'r2_delivery_verified';

	/**
	 * WP-config.php constant for the API token.
	 */
	const CONFIG_API_TOKEN = 'BILIMO_R2_API_TOKEN';

	/**
	 * Server-owned offload_setting fields: never sent to the browser, never saved from the settings form.
	 */
	const SERVER_FIELDS = array( self::SETTING_API_TOKEN, self::SETTING_ACCESS_KEY_ID, self::SETTING_VERIFIED_CREDENTIALS, self::SETTING_DELIVERY_VERIFIED );

	/**
	 * Fields only the setup routes write: sent to the browser, never taken from the settings form.
	 */
	const SERVER_WRITTEN = array( self::SETTING_ACCOUNT_ID, self::SETTING_BUCKET, self::SETTING_PUBLIC_URL );

	/**
	 * Cloudflare API error codes for a rejected or malformed token.
	 */
	const INVALID_TOKEN_CODES = array( 1000, 6003, 9109, 10000 );

	/**
	 * Provider name shown to users.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return __( 'Cloudflare R2', 'bili-media-offload' );
	}

	/**
	 * Whether R2 is selected with a bucket and a public URL saved.
	 *
	 * @return bool
	 */
	public static function can_serve(): bool {
		return Offload::is_service_active( self::ID ) && '' !== Utils::get_setting_field( self::SETTING_BUCKET ) && '' !== self::get_public_url();
	}

	/**
	 * R2's `service_data`: the account, the selected bucket and its public URL (R2 has no regions).
	 *
	 * @return array{account_id: string, bucket: string, public_url: string}
	 */
	public static function get_service_data(): array {
		return array(
			'account_id' => self::get_account_id(),
			'bucket'     => Utils::get_setting_field( self::SETTING_BUCKET ),
			'public_url' => self::get_public_url(),
		);
	}

	/**
	 * Bucket and signing region for requests on an item; R2 always signs with DEFAULT_REGION.
	 *
	 * @param array $service_data Location stored in the item's offload meta.
	 * @return array{bucket: string, region: string}
	 */
	public static function get_request_location( array $service_data ): array {
		// A bucket stored under another Cloudflare account is out of reach of this token: no bucket.
		$account = (string) ( $service_data['account_id'] ?? '' );

		return array(
			'bucket' => '' === $account || self::get_account_id() === $account ? trim( (string) ( $service_data['bucket'] ?? '' ) ) : '',
			'region' => self::DEFAULT_REGION,
		);
	}

	/**
	 * Public URL of an object, under the public URL stored with the item.
	 *
	 * @param array  $service_data `account_id`, `bucket` and `public_url`.
	 * @param string $key          Object key.
	 * @return string Empty when the item has no public URL.
	 */
	public static function get_object_url( array $service_data, string $key ): string {
		$public_url = untrailingslashit( trim( (string) ( $service_data['public_url'] ?? '' ) ) );

		return '' !== $public_url ? $public_url . Utils::canonical_uri( $key ) : '';
	}

	/**
	 * S3 credentials derived from the API token: its ID and the SHA-256 of its value.
	 *
	 * @return array{access_key_id: string, secret_access_key: string, source: string}|null
	 */
	public static function get_credentials(): ?array {
		$token         = self::get_api_token();
		$access_key_id = Utils::get_setting_field( self::SETTING_ACCESS_KEY_ID );
		if ( '' === $token || '' === $access_key_id ) {
			return null;
		}

		return array(
			'access_key_id'     => $access_key_id,
			'secret_access_key' => hash( 'sha256', $token ),
			'source'            => self::has_config_credentials() ? 'wp-config' : 'settings',
		);
	}

	/**
	 * Whether the API token is set in wp-config.php.
	 *
	 * @return bool
	 */
	public static function has_config_credentials(): bool {
		return defined( self::CONFIG_API_TOKEN ) && '' !== trim( (string) constant( self::CONFIG_API_TOKEN ) );
	}

	/**
	 * Save the token, look up its account and ID when needed, and save a picked bucket with its public URL.
	 *
	 * @param array $body Request body: `api_token` and/or `bucket`.
	 * @return array|\WP_Error `bucket` and `public_url` when a bucket was sent.
	 */
	public static function save_connection_fields( array $body ) {
		$token = sanitize_text_field( (string) ( $body['api_token'] ?? '' ) );
		if ( '' !== $token && ! self::has_config_credentials() ) {
			Utils::update_setting_fields( array( self::SETTING_API_TOKEN => $token ) );
		}

		// A new token, or one that never connected, needs its account and ID.
		if ( ! self::is_connection_verified() || '' === self::get_account_id() ) {
			$identity = self::find_token_identity();
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			Utils::update_setting_fields( $identity );
		}

		if ( ! isset( $body['bucket'] ) ) {
			return array();
		}
		$bucket = sanitize_text_field( (string) $body['bucket'] );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $bucket ) ) {
			return new \WP_Error( 'InvalidBucketName', __( 'The bucket name is not valid.', 'bili-media-offload' ) );
		}
		$public_url = self::find_public_url( $bucket );
		if ( is_wp_error( $public_url ) ) {
			return $public_url;
		}
		Utils::update_setting_fields(
			array(
				self::SETTING_BUCKET     => $bucket,
				self::SETTING_PUBLIC_URL => $public_url,
			)
		);

		return array(
			'bucket'     => $bucket,
			'public_url' => $public_url,
		);
	}

	/**
	 * Turn on the bucket's r2.dev URL and save it as the public URL.
	 *
	 * @return array{public_url: string}|\WP_Error
	 */
	public static function enable_public_access() {
		$bucket  = Utils::get_setting_field( self::SETTING_BUCKET );
		$managed = self::api_request( 'PUT', self::bucket_path( $bucket ) . '/domains/managed', array( 'enabled' => true ) );
		if ( is_wp_error( $managed ) ) {
			return $managed;
		}

		$domain = (string) ( $managed['domain'] ?? '' );
		if ( '' === $domain ) {
			return new \WP_Error( 'NoPublicUrl', __( 'Cloudflare did not return the r2.dev URL.', 'bili-media-offload' ) );
		}
		$public_url = 'https://' . $domain;
		Utils::update_setting_fields( array( self::SETTING_PUBLIC_URL => $public_url ) );

		return array( 'public_url' => $public_url );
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
		// R2 rejects max-buckets.
		return Utils::list_buckets( self::class );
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
	 * Whether a probe object uploaded to the bucket can be fetched from the public URL.
	 *
	 * @param string $bucket R2 bucket.
	 * @param string $region Signing region.
	 * @return bool|null Null when there is no public URL or the probe can't be uploaded or fetched.
	 */
	public static function is_bucket_public( string $bucket, string $region ): ?bool {
		$public_url = self::get_public_url();
		if ( '' === $public_url ) {
			return null;
		}
		// A public URL that already served the probe is trusted, so page loads cost no R2 operations.
		if ( Utils::get_setting_field( self::SETTING_DELIVERY_VERIFIED ) === $public_url ) {
			return true;
		}

		$key    = Offload::get_object_key( 'bilimo-delivery-check.txt' );
		$upload = Utils::signed_request( self::class, 'PUT', Utils::object_uri( $bucket, $key ), array(), 'ok', $region, array( 'content-type' => 'text/plain' ) );
		if ( is_wp_error( $upload ) ) {
			return null;
		}
		$response = wp_remote_head( $public_url . Utils::canonical_uri( $key ), array( 'timeout' => 10 ) );
		self::delete_objects( $bucket, array( $key ), $region );

		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return false;
		}
		Utils::update_setting_fields( array( self::SETTING_DELIVERY_VERIFIED => $public_url ) );

		return true;
	}

	/**
	 * R2 buckets have no region lookup.
	 *
	 * @return string
	 */
	public static function get_bucket_region(): string {
		return self::DEFAULT_REGION;
	}

	/**
	 * The account's S3 API host.
	 *
	 * @return string
	 */
	public static function get_host(): string {
		return rawurlencode( self::get_account_id() ) . '.r2.cloudflarestorage.com';
	}

	/**
	 * The token's account ID and token ID, from the Cloudflare API.
	 *
	 * @return array<string, string>|\WP_Error Setting field => value.
	 */
	private static function find_token_identity() {
		$accounts = self::api_request( 'GET', '/accounts' );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		if ( count( $accounts ) > 1 ) {
			return new \WP_Error( 'MultipleAccounts', __( 'This token can access several accounts. Create an Account API token for the account that holds your bucket.', 'bili-media-offload' ) );
		}
		$account_id = (string) ( $accounts[0]['id'] ?? '' );
		if ( '' === $account_id ) {
			return new \WP_Error( 'NoAccount', __( 'This token cannot access any Cloudflare account.', 'bili-media-offload' ) );
		}

		$token = self::api_request( 'GET', '/accounts/' . rawurlencode( $account_id ) . '/tokens/verify' );
		if ( is_wp_error( $token ) ) {
			// User API tokens are verified on the user endpoint.
			$token = self::api_request( 'GET', '/user/tokens/verify' );
		}
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		return array(
			self::SETTING_ACCOUNT_ID    => $account_id,
			self::SETTING_ACCESS_KEY_ID => (string) ( $token['id'] ?? '' ),
		);
	}

	/**
	 * The bucket's public URL: its first active custom domain, else its enabled r2.dev URL, else ''.
	 *
	 * @param string $bucket R2 bucket.
	 * @return string|\WP_Error
	 */
	private static function find_public_url( string $bucket ) {
		$path   = self::bucket_path( $bucket ) . '/domains/';
		$custom = self::api_request( 'GET', $path . 'custom' );
		if ( is_wp_error( $custom ) ) {
			return $custom;
		}
		foreach ( (array) ( $custom['domains'] ?? array() ) as $domain ) {
			$status = (array) ( $domain['status'] ?? array() );
			if ( ! empty( $domain['enabled'] ) && 'active' === ( $status['ownership'] ?? '' ) && 'active' === ( $status['ssl'] ?? '' ) && ! empty( $domain['domain'] ) ) {
				return 'https://' . $domain['domain'];
			}
		}

		$managed = self::api_request( 'GET', $path . 'managed' );
		if ( is_wp_error( $managed ) ) {
			return $managed;
		}

		return ! empty( $managed['enabled'] ) && ! empty( $managed['domain'] ) ? 'https://' . $managed['domain'] : '';
	}

	/**
	 * Send one Cloudflare REST API request; only setup routes call it.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path under API_URL.
	 * @param array  $body   JSON body.
	 * @return array|\WP_Error The response's `result`.
	 */
	private static function api_request( string $method, string $path, array $body = array() ) {
		$token = self::get_api_token();
		if ( '' === $token ) {
			return new \WP_Error( 'MissingCredentials', __( 'The Cloudflare API token is not configured.', 'bili-media-offload' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		);
		if ( ! empty( $body ) ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::API_URL . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'HttpError', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( is_array( $data ) && true === ( $data['success'] ?? false ) ) {
			return (array) ( $data['result'] ?? array() );
		}

		$error = (array) ( $data['errors'][0] ?? array() );
		$code  = (int) ( $error['code'] ?? 0 );
		/* translators: 1: offload provider name, 2: HTTP status code. */
		$message = (string) ( $error['message'] ?? sprintf( __( '%1$s returned HTTP status %2$d.', 'bili-media-offload' ), self::get_name(), $status ) );
		if ( 401 === $status || in_array( $code, self::INVALID_TOKEN_CODES, true ) ) {
			$message = __( 'Cloudflare rejected the API token. Paste the token value from Cloudflare, not the Access Key ID or Secret Access Key.', 'bili-media-offload' );
			Utils::forget_verified_credentials( self::class );
		}

		return new \WP_Error( 'CloudflareApi' . $code, $message );
	}

	/**
	 * REST API path of a bucket.
	 *
	 * @param string $bucket R2 bucket.
	 * @return string
	 */
	private static function bucket_path( string $bucket ): string {
		return '/accounts/' . rawurlencode( self::get_account_id() ) . '/r2/buckets/' . rawurlencode( $bucket );
	}

	/**
	 * The API token from wp-config.php or the settings.
	 *
	 * @return string
	 */
	private static function get_api_token(): string {
		return trim( self::has_config_credentials() ? (string) constant( self::CONFIG_API_TOKEN ) : Utils::get_setting_field( self::SETTING_API_TOKEN ) );
	}

	/**
	 * The saved Cloudflare account ID.
	 *
	 * @return string
	 */
	private static function get_account_id(): string {
		return Utils::get_setting_field( self::SETTING_ACCOUNT_ID );
	}

	/**
	 * The saved public URL, without a trailing slash.
	 *
	 * @return string
	 */
	private static function get_public_url(): string {
		return untrailingslashit( Utils::get_setting_field( self::SETTING_PUBLIC_URL ) );
	}
}
