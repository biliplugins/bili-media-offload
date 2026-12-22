import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useFormContext } from 'react-hook-form';
import { SettingDivider, SettingHeading, Text } from './components';
import {
	BucketPicker,
	CredentialsSection,
	CurrentBucket,
	DeliveryStatus,
	OffloadTools,
	UrlPreview,
	useCredentials,
} from './Offload';
import {
	useDeliveryCheck,
	useEnablePublicAccess,
	useOffloadConnection,
} from './utils';

/**
 * The R2 bucket and its public URL; the bucket picker until one is chosen.
 *
 * @param {Object} props
 * @param {Object} props.setting The offload_setting form value.
 */
const R2BucketSettings = ( { setting, ...delivery } ) => {
	const { setValue } = useFormContext();
	const [ isChangingBucket, setIsChangingBucket ] = useState( false );
	const { testConnection: connect, isTesting: isSaving } =
		useOffloadConnection( 'r2', __( 'Cloudflare', 'bili-media-offload' ) );
	const { enablePublicAccess, isEnabling } = useEnablePublicAccess( 'r2' );
	const bucket = setting?.r2_bucket;
	const publicUrl = setting?.r2_public_url;
	const isR2Dev = /\.r2\.dev$/.test(
		publicUrl ? new URL( publicUrl ).hostname : ''
	);
	const bucketUrl = `https://dash.cloudflare.com/${ encodeURIComponent(
		setting?.r2_account_id || ''
	) }/r2/default/buckets/${ encodeURIComponent( bucket || '' ) }/settings`;

	// These fields are written by the server only; the form just shows them.
	const showSaved = ( field, value ) =>
		setValue( `offload_setting.${ field }`, value, { shouldDirty: false } );

	// Save a bucket (or detect its public URL again) through the connect route.
	const saveBucket = ( name, successMessage ) =>
		connect(
			{ fields: { bucket: name }, successMessage },
			{
				onSuccess: ( data ) => {
					showSaved( 'r2_bucket', data.bucket );
					showSaved( 'r2_public_url', data.public_url );
					setIsChangingBucket( false );
				},
			}
		);

	if ( ! bucket || isChangingBucket ) {
		return (
			<BucketPicker
				title={ __( 'R2 Bucket', 'bili-media-offload' ) }
				onUse={ ( name ) =>
					saveBucket(
						name,
						__( 'Bucket saved.', 'bili-media-offload' )
					)
				}
				busy={ isSaving }
			/>
		);
	}

	return (
		<>
			<CurrentBucket
				name="R2"
				label={ bucket }
				onChange={ () => setIsChangingBucket( true ) }
			>
				{ publicUrl && (
					<DeliveryStatus
						{ ...delivery }
						successMessage={ sprintf(
							/* translators: %s: public URL. */
							__(
								'Offloaded media will be served from %s.',
								'bili-media-offload'
							),
							publicUrl
						) }
						failMessage={ __(
							'Offloaded media cannot be delivered because the public URL does not serve the bucket’s files.',
							'bili-media-offload'
						) }
						fixUrl={ bucketUrl }
						fixLabel={ __(
							'Check the bucket in Cloudflare',
							'bili-media-offload'
						) }
					/>
				) }
			</CurrentBucket>

			<SettingDivider />
			<div className="flex flex-col gap-4">
				<SettingHeading
					title={ __( 'Public URL', 'bili-media-offload' ) }
					description={ __(
						'Found from the bucket’s custom domain, or its r2.dev URL.',
						'bili-media-offload'
					) }
				/>
				{ publicUrl ? (
					<div className="flex flex-wrap items-center gap-3">
						<Text
							value={ publicUrl }
							readOnly
							aria-label={ __(
								'Public URL',
								'bili-media-offload'
							) }
							className="min-w-0 flex-1 bg-slate-100 text-slate-500 sm:max-w-md"
						/>
						<span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">
							{ isR2Dev
								? __( 'r2.dev', 'bili-media-offload' )
								: __( 'Custom domain', 'bili-media-offload' ) }
						</span>
						<button
							type="button"
							disabled={ isSaving }
							onClick={ () =>
								saveBucket(
									bucket,
									__(
										'Public URL detected.',
										'bili-media-offload'
									)
								)
							}
							className="border-none bg-transparent p-0 text-sm font-medium text-wp-blue underline disabled:cursor-not-allowed disabled:opacity-60"
						>
							{ isSaving
								? __( 'Detecting…', 'bili-media-offload' )
								: __( 'Detect again', 'bili-media-offload' ) }
						</button>
					</div>
				) : (
					<div className="flex flex-wrap items-center gap-3">
						<button
							type="button"
							disabled={ isEnabling }
							onClick={ () =>
								enablePublicAccess( undefined, {
									onSuccess: ( data ) =>
										showSaved(
											'r2_public_url',
											data.public_url
										),
								} )
							}
							className="inline-flex items-center justify-center rounded-xl bg-wp-blue px-5 py-2.5 text-sm font-medium text-white transition hover:bg-wp-blue-hover disabled:cursor-not-allowed disabled:opacity-60"
						>
							{ isEnabling
								? __( 'Enabling…', 'bili-media-offload' )
								: __(
										'Enable r2.dev URL',
										'bili-media-offload'
								  ) }
						</button>
						<a
							href={ bucketUrl }
							target="_blank"
							rel="noopener noreferrer"
							className="text-sm text-wp-blue underline hover:text-wp-blue-hover"
						>
							{ __(
								'Connect a custom domain in Cloudflare',
								'bili-media-offload'
							) }
						</a>
					</div>
				) }
				{ isR2Dev && (
					<div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
						{ __(
							'r2.dev is rate-limited and meant for testing. Connect a custom domain for a live site.',
							'bili-media-offload'
						) }
					</div>
				) }
			</div>

			{ publicUrl && <UrlPreview baseUrl={ publicUrl } /> }
		</>
	);
};

const credentialFields = [
	{
		key: 'api_token',
		label: __( 'Cloudflare API token', 'bili-media-offload' ),
		type: 'password',
	},
];

/**
 * Cloudflare R2 settings: the API token, then the bucket and its public URL, then the bulk tools.
 *
 * @param {Object}  props
 * @param {Element} props.children General offload settings shown first.
 */
const CloudflareR2 = ( { children } ) => {
	const { watch } = useFormContext();
	const setting = watch( 'offload_setting' );
	const credentials = useCredentials(
		'r2',
		credentialFields,
		__( 'Cloudflare', 'bili-media-offload' )
	);
	const bucket = setting?.r2_bucket;
	const publicUrl = setting?.r2_public_url;
	const hasConnectionError = Boolean( credentials.connectionError );
	const delivery = useDeliveryCheck(
		'r2',
		bucket,
		publicUrl,
		credentials.isReady && Boolean( bucket )
	);
	// Offloading needs a connection and a public URL that serves the files.
	const toolsDisabled =
		! credentials.isReady ||
		! publicUrl ||
		delivery.deliveryCheck?.deliverable === false;

	return (
		<div className="space-y-4">
			<section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
				{ children }

				<SettingDivider />
				<CredentialsSection
					{ ...credentials }
					title={ __( 'Cloudflare API Token', 'bili-media-offload' ) }
					description={ __(
						'Cloudflare \u2192 R2 \u2192 Manage API tokens \u2192 Create Account API token (Admin Read & Write).',
						'bili-media-offload'
					) }
					helpUrl="https://developers.cloudflare.com/r2/api/tokens/"
					helpLabel={ __(
						'How to create an R2 API token?',
						'bili-media-offload'
					) }
					changeMessage={ __(
						'The current Cloudflare connection will be closed and you will need to enter a new API token to reconnect. Please back up your current bucket data before continuing.',
						'bili-media-offload'
					) }
				/>

				{ credentials.isReady && (
					<R2BucketSettings setting={ setting } { ...delivery } />
				) }
			</section>

			{ bucket && ( credentials.isReady || hasConnectionError ) && (
				<OffloadTools disabled={ toolsDisabled } />
			) }
		</div>
	);
};

export default CloudflareR2;
