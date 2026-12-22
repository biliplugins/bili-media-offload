import { __ } from '@wordpress/i18n';
import { useFormContext } from 'react-hook-form';
import { SettingDivider } from './components';
import {
	BucketPicker,
	CredentialsSection,
	CurrentBucket,
	DeliveryStatus,
	OffloadTools,
	UrlPreview,
	useCredentials,
} from './Offload';
import { useDeliveryCheck } from './utils';

/**
 * Setter for the selected bucket and region in the shared settings form.
 *
 * @return {Function} ( bucket, region ) => void; '' clears the selection.
 */
const useSetBucket = () => {
	const { setValue } = useFormContext();

	return ( bucket, region ) => {
		setValue( 'offload_setting.bucket', bucket, { shouldDirty: true } );
		setValue( 'offload_setting.region', region, { shouldDirty: true } );
	};
};

/**
 * Public base URL of a bucket. Mirrors Amazon_S3::get_object_url() on the PHP side.
 *
 * @param {string} bucket S3 bucket.
 * @param {string} region AWS region.
 * @return {string} Bucket URL.
 */
const getS3BucketUrl = ( bucket, region ) =>
	region === 'us-east-1'
		? `https://${ bucket }.s3.amazonaws.com`
		: `https://${ bucket }.s3.${ region }.amazonaws.com`;

/**
 * The selected bucket: delivery check, URL preview, Remove Local Media and "Change Bucket".
 *
 * @param {Object} props
 * @param {Object} props.s3Settings The offload_setting form value (has a bucket).
 */
const BucketSettings = ( { s3Settings, ...delivery } ) => {
	const setBucket = useSetBucket();

	return (
		<>
			<CurrentBucket
				name="S3"
				label={ `${ s3Settings.bucket } (${ s3Settings.region })` }
				onChange={ () => setBucket( '', '' ) }
			>
				<DeliveryStatus
					{ ...delivery }
					successMessage={ __(
						'The bucket is publicly readable. Offloaded media will be served from Amazon S3.',
						'bili-media-offload'
					) }
					failMessage={ __(
						'Offloaded media cannot be delivered because the bucket is not publicly readable.',
						'bili-media-offload'
					) }
					fixUrl={ `https://s3.console.aws.amazon.com/s3/buckets/${ encodeURIComponent(
						s3Settings.bucket
					) }?region=${ encodeURIComponent(
						s3Settings.region
					) }&tab=permissions` }
					fixLabel={ __(
						'Edit bucket security',
						'bili-media-offload'
					) }
				/>
			</CurrentBucket>
			<UrlPreview
				baseUrl={ getS3BucketUrl(
					s3Settings.bucket,
					s3Settings.region
				) }
			/>
		</>
	);
};

const credentialFields = [
	{
		key: 'access_key_id',
		label: __( 'Access Key ID', 'bili-media-offload' ),
	},
	{
		key: 'secret_access_key',
		label: __( 'Secret Access Key', 'bili-media-offload' ),
		type: 'password',
	},
];

/**
 * Amazon S3 settings: credentials, then the bucket, then the bulk tools.
 *
 * @param {Object}  props
 * @param {Element} props.children General offload settings shown first.
 */
const AmazonS3 = ( { children } ) => {
	const { watch } = useFormContext();
	const s3Settings = watch( 'offload_setting' );
	const credentials = useCredentials( 's3', credentialFields, 'AWS' );
	const hasBucket = Boolean( s3Settings?.bucket );
	// On a connection error the bulk tools stay visible but disabled.
	const hasConnectionError = Boolean( credentials.connectionError );
	const setBucket = useSetBucket();
	const delivery = useDeliveryCheck(
		's3',
		s3Settings?.bucket,
		s3Settings?.region,
		credentials.isReady && hasBucket
	);
	// Offloading can't work without a connection or from a bucket that isn't publicly readable.
	const toolsDisabled =
		! credentials.isReady || delivery.deliveryCheck?.deliverable === false;

	return (
		<div className="space-y-4">
			<section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
				{ children }

				<SettingDivider />
				<CredentialsSection
					{ ...credentials }
					title={ __( 'AWS Credentials', 'bili-media-offload' ) }
					description={ __(
						'Connect an AWS account to choose a bucket for your media.',
						'bili-media-offload'
					) }
					helpUrl="https://biliplugins.com/how-to-get-your-aws-access-key-id-secret-access-key-for-media-library-manager/"
					helpLabel={ __(
						'How to get AWS credentials?',
						'bili-media-offload'
					) }
					changeMessage={ __(
						'The current AWS connection will be closed and you will need to enter a new Access Key ID and Secret Access Key to reconnect. Please back up your current bucket data before continuing.',
						'bili-media-offload'
					) }
				/>

				{ credentials.isReady &&
					( hasBucket ? (
						<BucketSettings
							s3Settings={ s3Settings }
							{ ...delivery }
						/>
					) : (
						<BucketPicker
							title={ __( 'S3 Bucket', 'bili-media-offload' ) }
							onUse={ setBucket }
						/>
					) ) }
			</section>

			{ hasBucket && ( credentials.isReady || hasConnectionError ) && (
				<OffloadTools disabled={ toolsDisabled } />
			) }
		</div>
	);
};

export default AmazonS3;
