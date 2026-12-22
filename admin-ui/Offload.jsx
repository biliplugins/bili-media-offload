import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { useFormContext, useWatch } from 'react-hook-form';
import { toast } from 'react-hot-toast';
import { RiUploadCloud2Line } from 'react-icons/ri';
import {
	TbAlertTriangle,
	TbCircleCheck,
	TbCloudUpload,
	TbLoader2,
	TbReload,
} from 'react-icons/tb';
import {
	Modal,
	Radio,
	SettingDivider,
	SettingHeading,
	Switch,
	Text,
} from './components';
import {
	useBulkOffload,
	useDeliveryCheck,
	useEnablePublicAccess,
	useOffloadBuckets,
	useOffloadBulkJob,
	useOffloadConnection,
	useOffloadedCounts,
} from './utils';

// Each provider's value, label and regions, from the page load.
const providers = window.bilimo?.offloadProviders || [];

// Example bucket name from the site's host, e.g. example-com-media.
const exampleBucket = `${ window.location.hostname
	.toLowerCase()
	.replace( /[^a-z0-9]+/g, '-' )
	.replace( /^-+|-+$/g, '' )
	.slice( 0, 57 ) }-media`;

/**
 * Bucket setup: select an existing bucket or create one.
 *
 * @param {Object}   props
 * @param {string}   props.title Section title.
 * @param {Function} props.onUse ( bucket, region ) => void; saves the chosen bucket.
 * @param {boolean}  props.busy  Disables the buttons while the bucket is being saved.
 */
export const BucketPicker = ( { title, onUse, busy = false } ) => {
	const service = useWatch( { name: 'offload_setting.service' } );
	// The selected provider's regions, slug => name; the select shows only with more than one.
	const regions = Object.entries(
		providers.find( ( provider ) => provider.value === service )?.regions ||
			{}
	);
	const [ setupMode, setSetupMode ] = useState( 'select' );
	const [ selectedBucket, setSelectedBucket ] = useState( '' );
	const [ newBucket, setNewBucket ] = useState( '' );
	const [ newRegion, setNewRegion ] = useState( regions[ 0 ]?.[ 0 ] );
	const showRegions = regions.length > 1;
	const {
		buckets,
		isLoadingBuckets,
		bucketError,
		createBucket,
		isCreatingBucket,
	} = useOffloadBuckets( service );

	const handleCreateBucket = () => {
		createBucket(
			{ bucket: newBucket, region: newRegion },
			{
				onSuccess: ( bucket ) => onUse( bucket.bucket, bucket.region ),
			}
		);
	};

	const handleSelectBucket = () => {
		const bucket = buckets.find( ( item ) => item.name === selectedBucket );
		if ( bucket ) {
			onUse( bucket.name, bucket.region );
		}
	};

	return (
		<>
			<SettingDivider />
			<div className="flex flex-col gap-4">
				<SettingHeading
					title={ title }
					description={ __(
						'Select an existing bucket or create one for your media. Bucket names with dots (.) are not supported, as their files cannot be served over HTTPS.',
						'bili-media-offload'
					) }
				/>

				<div
					className="flex flex-wrap gap-2"
					role="group"
					aria-label={ __(
						'Bucket setup mode',
						'bili-media-offload'
					) }
				>
					{ [
						{
							value: 'select',
							label: __(
								'Select existing',
								'bili-media-offload'
							),
						},
						{
							value: 'create',
							label: __( 'Create new', 'bili-media-offload' ),
						},
					].map( ( mode ) => (
						<button
							key={ mode.value }
							type="button"
							aria-pressed={ setupMode === mode.value }
							onClick={ () => setSetupMode( mode.value ) }
							className={ `rounded-lg px-4 py-2 text-sm font-medium transition ${
								setupMode === mode.value
									? 'bg-wp-blue text-white'
									: 'text-slate-600 ring-1 ring-inset ring-slate-300 hover:bg-slate-50'
							}` }
						>
							{ mode.label }
						</button>
					) ) }
				</div>

				{ setupMode === 'select' && (
					<div className="space-y-3">
						{ isLoadingBuckets && (
							<p className="text-sm text-slate-500" role="status">
								{ __(
									'Loading buckets…',
									'bili-media-offload'
								) }
							</p>
						) }
						{ bucketError && (
							<p
								className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
								role="alert"
							>
								{ bucketError?.message ||
									__(
										'Failed to load buckets.',
										'bili-media-offload'
									) }
							</p>
						) }
						{ ! isLoadingBuckets &&
							! bucketError &&
							buckets.length === 0 && (
								<p className="text-sm text-slate-500">
									{ __(
										'No buckets found. Create one to continue.',
										'bili-media-offload'
									) }
								</p>
							) }
						{ buckets.length > 0 && (
							<div className="flex flex-wrap items-end gap-3">
								<div className="flex min-w-0 flex-1 flex-col gap-2 sm:max-w-md">
									<label
										htmlFor="bilimo-bucket-select"
										className="text-sm font-medium text-slate-900"
									>
										{ __( 'Bucket', 'bili-media-offload' ) }
									</label>
									<select
										id="bilimo-bucket-select"
										value={ selectedBucket }
										onChange={ ( event ) =>
											setSelectedBucket(
												event.target.value
											)
										}
										className="block h-10 w-full max-w-none rounded-md border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-wp-blue focus:outline-none"
									>
										<option value="">
											{ __(
												'Choose a bucket',
												'bili-media-offload'
											) }
										</option>
										{ buckets.map( ( bucket ) => (
											<option
												key={ bucket.name }
												value={ bucket.name }
											>
												{ showRegions
													? `${ bucket.name } (${ bucket.region })`
													: bucket.name }
											</option>
										) ) }
									</select>
								</div>
								<button
									type="button"
									disabled={ ! selectedBucket || busy }
									onClick={ handleSelectBucket }
									className="inline-flex items-center justify-center rounded-xl bg-wp-blue px-5 py-2.5 text-sm font-medium text-white transition hover:bg-wp-blue-hover disabled:cursor-not-allowed disabled:opacity-60"
								>
									{ __(
										'Use this bucket',
										'bili-media-offload'
									) }
								</button>
							</div>
						) }
					</div>
				) }

				{ setupMode === 'create' && (
					<div
						className={ `grid gap-4 ${
							showRegions
								? 'sm:grid-cols-[minmax(0,1fr)_minmax(12rem,0.7fr)]'
								: ''
						}` }
					>
						<div className="flex flex-col gap-2">
							<label
								htmlFor="bilimo-new-bucket"
								className="text-sm font-medium text-slate-900"
							>
								{ __( 'Bucket name', 'bili-media-offload' ) }
							</label>
							<Text
								id="bilimo-new-bucket"
								value={ newBucket }
								onChange={ ( event ) =>
									setNewBucket( event.target.value )
								}
								className="w-full"
								aria-describedby="bilimo-new-bucket-help"
							/>
							<p
								id="bilimo-new-bucket-help"
								className="text-sm text-slate-500"
							>
								{ sprintf(
									/* translators: %s: example bucket name. */
									__(
										'Lowercase letters, numbers and hyphens, e.g. %s',
										'bili-media-offload'
									),
									exampleBucket
								) }
							</p>
						</div>
						{ showRegions && (
							<div className="flex flex-col gap-2">
								<label
									htmlFor="bilimo-bucket-region"
									className="text-sm font-medium text-slate-900"
								>
									{ __( 'Region', 'bili-media-offload' ) }
								</label>
								<select
									id="bilimo-bucket-region"
									value={ newRegion }
									onChange={ ( event ) =>
										setNewRegion( event.target.value )
									}
									className="block h-10 w-full max-w-none rounded-md border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-wp-blue focus:outline-none"
								>
									{ regions.map( ( [ slug, name ] ) => (
										<option key={ slug } value={ slug }>
											{ `${ name } (${ slug })` }
										</option>
									) ) }
								</select>
							</div>
						) }
						<button
							type="button"
							disabled={
								! newBucket.trim() || isCreatingBucket || busy
							}
							onClick={ handleCreateBucket }
							className="inline-flex items-center justify-center justify-self-start rounded-xl bg-wp-blue px-5 py-2.5 text-sm font-medium text-white transition hover:bg-wp-blue-hover disabled:cursor-not-allowed disabled:opacity-60 sm:col-span-2"
						>
							{ isCreatingBucket
								? __( 'Creating…', 'bili-media-offload' )
								: __(
										'Create and use bucket',
										'bili-media-offload'
								  ) }
						</button>
					</div>
				) }
			</div>
		</>
	);
};

/**
 * A provider's credentials state: the entered fields, the connection test and its handlers.
 *
 * @param {string} service Provider id, a key of `window.bilimo.offloadCredentials`.
 * @param {Array}  fields  Inputs: `{ key, label, type }`; `key` is the field sent to the connect route.
 * @param {string} name    Provider name used in messages.
 * @return {Object} State and handlers for CredentialsSection; `isReady` once connected.
 */
export const useCredentials = ( service, fields, name ) => {
	const saved = window.bilimo.offloadCredentials?.[ service ] || {};
	// Credentials are never sent to the browser; new ones go to the server with "Save and Connect".
	const [ values, setValues ] = useState( {} );
	const [ credentialsConfigured, setCredentialsConfigured ] = useState(
		Boolean( saved.configured )
	);
	const credentialsLocked = Boolean( saved.locked );
	const [ isEditingCredentials, setIsEditingCredentials ] = useState( false );
	const [ isCredentialsChangeModalOpen, setIsCredentialsChangeModalOpen ] =
		useState( false );
	const {
		testConnection,
		isTesting,
		isConnected: hasConnectedNow,
		connectionError,
		resetConnection,
	} = useOffloadConnection( service, name );
	// Credentials that already connected once are trusted on load (the server
	// forgets them when they change or the provider rejects them), so the page needn't
	// call the provider just to show the tick.
	const [ isSavedConnectionTrusted, setIsSavedConnectionTrusted ] = useState(
		Boolean( saved.verified )
	);
	const isConnected =
		hasConnectedNow || ( isSavedConnectionTrusted && ! connectionError );

	// Test saved (or wp-config.php) credentials once on load, unless they are
	// already verified.
	const initialConnection = useRef( false );
	useEffect( () => {
		// Only on load: "Change Credentials" must not reconnect with the old keys.
		if ( initialConnection.current ) {
			return;
		}
		initialConnection.current = true;
		if ( credentialsConfigured && ! isSavedConnectionTrusted ) {
			testConnection( { silent: true } );
		}
	}, [ credentialsConfigured, isSavedConnectionTrusted, testConnection ] );

	const handleTestConnection = () => {
		if (
			! credentialsLocked &&
			fields.some( ( field ) => ! values[ field.key ]?.trim() )
		) {
			toast.error(
				sprintf(
					/* translators: %s: offload provider name. */
					__(
						'Enter every %s credential field to continue.',
						'bili-media-offload'
					),
					name
				)
			);
			return;
		}
		testConnection(
			{ fields: values },
			{
				onSuccess: () => {
					setCredentialsConfigured( true );
					setIsEditingCredentials( false );
					setValues( {} );
				},
			}
		);
	};

	const handleChangeCredentials = () => {
		resetConnection();
		setIsSavedConnectionTrusted( false );
		setIsEditingCredentials( true );
		setIsCredentialsChangeModalOpen( false );
	};

	return {
		name,
		fields,
		values,
		setValue: ( key, value ) =>
			setValues( ( current ) => ( { ...current, [ key ]: value } ) ),
		credentialsConfigured,
		credentialsLocked,
		isEditingCredentials,
		isCredentialsChangeModalOpen,
		setIsCredentialsChangeModalOpen,
		isTesting,
		isConnected,
		connectionError,
		handleTestConnection,
		handleChangeCredentials,
		isReady: credentialsConfigured && isConnected,
	};
};

/**
 * A provider's credentials form, connection status and "Change Credentials".
 *
 * @param {Object} props               useCredentials() result, plus:
 * @param {string} props.title         Section title.
 * @param {string} props.description   Section description.
 * @param {string} props.helpUrl       How-to page.
 * @param {string} props.helpLabel     How-to link text.
 * @param {string} props.changeMessage "Change Credentials" prompt text.
 */
export const CredentialsSection = ( {
	title,
	description,
	helpUrl,
	helpLabel,
	changeMessage,
	...credentials
} ) => {
	const {
		name,
		fields,
		values,
		setValue,
		credentialsConfigured,
		credentialsLocked,
		isEditingCredentials,
		isCredentialsChangeModalOpen,
		setIsCredentialsChangeModalOpen,
		isTesting,
		isConnected,
		connectionError,
		handleTestConnection,
		handleChangeCredentials,
	} = credentials;
	const isConnecting = ! isConnected && ( isTesting || ! connectionError );

	// A verified connection is shown as a tick next to the heading; this status
	// box is only for connecting and failed connections.
	let credentialStatusClass = 'border-amber-200 bg-amber-50 text-amber-700';
	let CredentialStatusIcon = TbAlertTriangle;
	let credentialStatusMessage = sprintf(
		/* translators: %s: offload provider name. */
		__( 'The %s connection could not be verified.', 'bili-media-offload' ),
		name
	);
	if ( isConnecting ) {
		credentialStatusClass = 'border-slate-200 bg-slate-50 text-slate-600';
		CredentialStatusIcon = TbLoader2;
		credentialStatusMessage = sprintf(
			/* translators: %s: offload provider name. */
			__( 'Connecting to %s…', 'bili-media-offload' ),
			name
		);
	} else if ( credentialsLocked ) {
		credentialStatusMessage = __(
			'Credentials configured via wp-config.php, but the connection could not be verified.',
			'bili-media-offload'
		);
	}

	// Saved credentials connect automatically; the form (and its button) is only
	// shown when credentials still need to be entered or are being changed.
	const showCredentialsForm =
		! credentialsLocked &&
		( ! credentialsConfigured || isEditingCredentials );

	return (
		<>
			<div className="flex flex-col gap-4">
				<div className="flex items-start justify-between gap-2">
					<div className="flex-1">
						<SettingHeading
							title={
								<span className="inline-flex items-center gap-1.5">
									{ title }
									{ isConnected && (
										<TbCircleCheck
											className="size-5 text-green-600"
											role="img"
											aria-label={ sprintf(
												/* translators: %s: offload provider name. */
												__(
													'%s connection verified',
													'bili-media-offload'
												),
												name
											) }
										/>
									) }
								</span>
							}
							description={
								<>
									{ description }{ ' ' }
									<a
										href={ helpUrl }
										target="_blank"
										rel="noopener noreferrer"
										className="text-wp-blue underline hover:text-wp-blue-hover"
									>
										{ helpLabel }
									</a>
								</>
							}
						/>
					</div>
					{ credentialsConfigured &&
						! credentialsLocked &&
						! isEditingCredentials && (
							<button
								type="button"
								onClick={ () =>
									setIsCredentialsChangeModalOpen( true )
								}
								className="flex items-center justify-center gap-2 rounded-lg font-medium shadow-xs transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue focus-visible:ring-offset-2 hover:cursor-pointer whitespace-nowrap text-slate-600 ring-1 ring-inset ring-slate-300 bg-white px-4 py-2 text-sm border-none cursor-pointer shrink-0"
							>
								{ __(
									'Change Credentials',
									'bili-media-offload'
								) }
							</button>
						) }
				</div>

				{ ! isConnected &&
					( ( credentialsConfigured && ! isEditingCredentials ) ||
						( showCredentialsForm && connectionError ) ) && (
						<div
							role="status"
							className={ `flex items-start gap-2 rounded-lg border px-4 py-3 text-sm ${ credentialStatusClass }` }
						>
							<CredentialStatusIcon
								className={ `mt-0.5 size-5 shrink-0${
									isConnecting ? ' animate-spin' : ''
								}` }
								aria-hidden="true"
							/>
							<p>{ credentialStatusMessage }</p>
						</div>
					) }

				{ showCredentialsForm && (
					<div className="grid gap-4 sm:grid-cols-2">
						{ fields.map( ( field ) => (
							<div
								key={ field.key }
								className="flex flex-col gap-2"
							>
								<label
									htmlFor={ `bilimo-credential-${ field.key }` }
									className="text-sm font-medium text-slate-900"
								>
									{ field.label }
								</label>
								<Text
									type={ field.type }
									value={ values[ field.key ] || '' }
									onChange={ ( event ) =>
										setValue(
											field.key,
											event.target.value
										)
									}
									id={ `bilimo-credential-${ field.key }` }
									className="w-full"
									autoComplete={
										field.type === 'password'
											? 'new-password'
											: 'off'
									}
								/>
							</div>
						) ) }
					</div>
				) }

				{ showCredentialsForm && (
					<div className="flex flex-wrap items-center gap-3">
						<button
							type="button"
							disabled={ isTesting }
							onClick={ handleTestConnection }
							className="inline-flex items-center justify-center rounded-xl bg-wp-blue px-5 py-2.5 text-sm font-medium text-white transition hover:bg-wp-blue-hover disabled:cursor-not-allowed disabled:opacity-60"
						>
							{ isTesting
								? __( 'Connecting…', 'bili-media-offload' )
								: __(
										'Save and Connect',
										'bili-media-offload'
								  ) }
						</button>
					</div>
				) }
			</div>
			<Modal
				isOpen={ isCredentialsChangeModalOpen }
				onClose={ () => setIsCredentialsChangeModalOpen( false ) }
				onConfirm={ handleChangeCredentials }
				title={ sprintf(
					/* translators: %s: offload provider name. */
					__( 'Change %s credentials', 'bili-media-offload' ),
					name
				) }
				message={ changeMessage }
				confirmLabel={ __(
					'Change credentials',
					'bili-media-offload'
				) }
				cancelLabel={ __( 'Cancel', 'bili-media-offload' ) }
			/>
		</>
	);
};

/**
 * The selected bucket, read-only, with "Change Bucket" and its prompt.
 *
 * @param {Object}   props
 * @param {string}   props.name     Short provider name used in the title.
 * @param {string}   props.label    Text shown for the bucket.
 * @param {Function} props.onChange Runs once the change is confirmed.
 * @param {Element}  props.children Shown under the bucket.
 */
export const CurrentBucket = ( { name, label, onChange, children } ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );

	return (
		<>
			<SettingDivider />
			<div className="flex flex-col gap-4">
				<SettingHeading
					title={ sprintf(
						/* translators: %s: short offload provider name. */
						__( '%s Bucket', 'bili-media-offload' ),
						name
					) }
					description={ __(
						'The bucket where offloaded media is stored. Bucket names with dots (.) are not supported, as their files cannot be served over HTTPS.',
						'bili-media-offload'
					) }
				/>
				<div className="flex flex-wrap items-end gap-3">
					<div className="flex min-w-0 flex-1 flex-col gap-2 sm:max-w-md">
						<label
							htmlFor="bilimo-current-bucket"
							className="text-sm font-medium text-slate-900"
						>
							{ __( 'Bucket', 'bili-media-offload' ) }
						</label>
						<select
							id="bilimo-current-bucket"
							value={ label }
							disabled
							className="block h-10 w-full max-w-none cursor-not-allowed rounded-md border border-gray-300 bg-slate-100 px-3 py-2 text-sm text-slate-500 shadow-sm"
						>
							<option value={ label }>{ label }</option>
						</select>
					</div>
					<button
						type="button"
						onClick={ () => setIsModalOpen( true ) }
						className="flex items-center justify-center gap-2 rounded-lg font-medium shadow-xs transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue focus-visible:ring-offset-2 hover:cursor-pointer whitespace-nowrap text-slate-600 ring-1 ring-inset ring-slate-300 bg-white h-10 px-4 text-sm border-none cursor-pointer shrink-0"
					>
						{ __( 'Change Bucket', 'bili-media-offload' ) }
					</button>
				</div>
				{ children }
			</div>
			<Modal
				isOpen={ isModalOpen }
				onClose={ () => setIsModalOpen( false ) }
				onConfirm={ () => {
					onChange();
					setIsModalOpen( false );
				} }
				title={ sprintf(
					/* translators: %s: short offload provider name. */
					__( 'Change %s bucket', 'bili-media-offload' ),
					name
				) }
				message={ __(
					'You can use the “Download Files to Server” tool to bring local copies back before switching, but this is not required. Offloaded media stays in its current bucket until Offload Media moves it to the new bucket. Files in the old bucket are not deleted. After switching, run Offload Media to offload your media to the new bucket.',
					'bili-media-offload'
				) }
				confirmLabel={ __( 'Change bucket', 'bili-media-offload' ) }
				cancelLabel={ __( 'Cancel', 'bili-media-offload' ) }
			/>
		</>
	);
};

/**
 * Result of the delivery check: a success note, or an alert with a fix link and "Check again".
 *
 * @param {Object}   props
 * @param {Object}   props.deliveryCheck      `/offload/delivery-check` result.
 * @param {Function} props.checkDeliveryAgain Runs the check again.
 * @param {boolean}  props.isCheckingDelivery Whether the check is running.
 * @param {string}   props.successMessage     Text when media can be served.
 * @param {string}   props.failMessage        Text when it can't.
 * @param {string}   props.fixUrl             Where to fix it.
 * @param {string}   props.fixLabel           Fix link text.
 */
export const DeliveryStatus = ( {
	deliveryCheck,
	checkDeliveryAgain,
	isCheckingDelivery,
	successMessage,
	failMessage,
	fixUrl,
	fixLabel,
} ) => (
	<>
		{ deliveryCheck?.deliverable === true && (
			<div
				className="flex items-start gap-2 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700"
				role="status"
			>
				<TbCircleCheck
					className="mt-0.5 size-5 shrink-0"
					aria-hidden="true"
				/>
				<p>{ successMessage }</p>
			</div>
		) }
		{ deliveryCheck?.deliverable === false && (
			<div
				className="flex items-start justify-between gap-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
				role="alert"
			>
				<div className="flex items-start gap-2">
					<TbAlertTriangle
						className="mt-0.5 size-5 shrink-0"
						aria-hidden="true"
					/>
					<p>
						{ failMessage }{ ' ' }
						<a
							href={ fixUrl }
							target="_blank"
							rel="noreferrer"
							className="font-medium underline"
						>
							{ fixLabel }
						</a>
					</p>
				</div>
				<button
					type="button"
					onClick={ () => checkDeliveryAgain() }
					disabled={ isCheckingDelivery }
					className="shrink-0 border-none bg-transparent p-0 font-medium text-red-700 underline disabled:cursor-not-allowed disabled:opacity-60"
				>
					{ isCheckingDelivery
						? __( 'Checking…', 'bili-media-offload' )
						: __( 'Check again', 'bili-media-offload' ) }
				</button>
			</div>
		) }
	</>
);

/**
 * Example URL of an offloaded file. Mirrors Offload::get_object_key() on the PHP side.
 *
 * @param {Object} props
 * @param {string} props.baseUrl URL the object key is appended to.
 */
export const UrlPreview = ( { baseUrl } ) => {
	const { keyPrefix = '', useYearMonth = true } =
		window.bilimo?.offloadUrlPreview || {};
	const now = new Date();
	const parts = [ keyPrefix ];
	if ( useYearMonth ) {
		parts.push(
			String( now.getFullYear() ),
			String( now.getMonth() + 1 ).padStart( 2, '0' )
		);
	}
	parts.push( 'sample-image.jpg' );

	return (
		<>
			<SettingDivider />
			<div className="flex flex-col gap-2">
				<SettingHeading
					title={ __( 'URL Preview', 'bili-media-offload' ) }
					description={ __(
						'Example of how an offloaded media URL will look.',
						'bili-media-offload'
					) }
				/>
				<div className="overflow-x-auto whitespace-nowrap rounded-md bg-slate-50 px-3 py-2 font-mono text-xs text-slate-600">
					{ `${ baseUrl }/${ parts.filter( Boolean ).join( '/' ) }` }
				</div>
			</div>
		</>
	);
};

const BulkOffload = () => {
	const {
		eligibleCount,
		offloadedCount,
		totalMediaCount,
		isActive,
		isBusy,
		hasOtherProvider,
		isLoadingStatus,
		isFetching,
		hasStatusError,
		refetch,
		startOffload,
		isStarting,
	} = useBulkOffload();

	const isOffloading = isStarting || isActive;
	const disabled =
		isOffloading ||
		! eligibleCount ||
		isBusy ||
		hasOtherProvider ||
		isLoadingStatus ||
		hasStatusError;

	return (
		<div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
			<div className="flex items-center justify-between">
				<h3 className="flex items-center gap-2 text-base font-medium text-slate-900">
					<TbCloudUpload
						className="size-6 text-wp-blue"
						aria-hidden
					/>
					{ __( 'Offload Status', 'bili-media-offload' ) }
				</h3>
				<button
					type="button"
					onClick={ refetch }
					disabled={ isFetching }
					className="flex h-8 w-8 items-center justify-center rounded-lg bg-transparent border-none p-0 text-wp-blue cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue disabled:opacity-50"
					aria-label={ __( 'Refresh', 'bili-media-offload' ) }
				>
					<TbReload
						className={ `size-5 ${
							isFetching ? 'animate-spin' : ''
						}` }
						aria-hidden
					/>
				</button>
			</div>

			<div className="flex items-center justify-between">
				<p className="flex items-center gap-2 text-base text-slate-700">
					<TbCircleCheck
						className="size-5 text-green-500"
						aria-hidden
					/>
					{ __( 'Media Offloaded', 'bili-media-offload' ) }
				</p>
				<p className="font-mono text-base text-slate-900">
					{ offloadedCount.toLocaleString() } /{ ' ' }
					{ totalMediaCount.toLocaleString() }
				</p>
			</div>

			{ hasStatusError && (
				<p className="text-sm text-red-600" role="alert">
					{ __(
						'Unable to load media status.',
						'bili-media-offload'
					) }
				</p>
			) }

			{ hasOtherProvider && (
				<p className="text-sm text-amber-700" role="status">
					{ __(
						'Files are being brought back from the previous provider. You can offload once that is done.',
						'bili-media-offload'
					) }
				</p>
			) }

			{ ! isOffloading &&
				! isLoadingStatus &&
				! hasStatusError &&
				! hasOtherProvider &&
				( isBusy || ! eligibleCount ) && (
					<p className="text-sm text-slate-600">
						{ isBusy
							? __(
									'Another tool is running. You can offload once it is done.',
									'bili-media-offload'
							  )
							: __(
									'Nothing to offload. All media is already offloaded.',
									'bili-media-offload'
							  ) }
					</p>
				) }

			<div className="border-t border-slate-200" />

			<div className="flex items-center justify-end">
				<button
					type="button"
					disabled={ disabled }
					onClick={ () => startOffload() }
					className={ `flex items-center justify-center gap-2 rounded-lg border-none bg-wp-blue px-4 py-2 text-sm font-medium text-white shadow-xs whitespace-nowrap transition hover:bg-wp-blue-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue focus-visible:ring-offset-2 ${
						disabled
							? 'cursor-not-allowed opacity-50'
							: 'cursor-pointer'
					}` }
				>
					{ isOffloading
						? __( 'Offloading…', 'bili-media-offload' )
						: __( 'Offload Media', 'bili-media-offload' ) }
					{ isOffloading && (
						<TbLoader2
							className="size-4 animate-spin"
							aria-hidden
						/>
					) }
				</button>
			</div>
		</div>
	);
};

/**
 * One bulk tool row of the Danger Zone card.
 *
 * @param {Object} props
 * @param {string} props.tool           "download", "delete_local" or "delete".
 * @param {string} props.title          Row title.
 * @param {string} props.description    Row description.
 * @param {string} props.label          Button label.
 * @param {string} props.activeLabel    Button label while the tool runs.
 * @param {string} props.errorMessage   Toast shown when the tool can't start.
 * @param {string} props.buttonClass    Button colour classes.
 * @param {Object} [props.confirm]      Modal `{ title, message, confirmLabel, variant }` to confirm first.
 * @param {string} [props.doneMessage]  Toast shown when the tool finishes with nothing left to do.
 * @param {string} [props.emptyMessage] Shown under the description when nothing needs the tool.
 */
const BulkToolRow = ( {
	tool,
	title,
	description,
	label,
	activeLabel,
	errorMessage,
	buttonClass,
	confirm,
	doneMessage,
	emptyMessage,
} ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const {
		eligibleCount,
		isActive,
		isBusy,
		isLoadingStatus,
		hasStatusError,
		start,
		isStarting,
	} = useOffloadBulkJob( tool, errorMessage );

	// Tell the user when the queue empties after it was running; items left eligible failed.
	const wasActive = useRef( isActive );
	useEffect( () => {
		if ( wasActive.current && ! isActive && doneMessage ) {
			if ( eligibleCount ) {
				toast.error(
					__(
						'Some media could not be processed. See Tools → Scheduled Actions for details.',
						'bili-media-offload'
					)
				);
			} else {
				toast.success( doneMessage );
			}
		}
		wasActive.current = isActive;
	}, [ isActive, eligibleCount, doneMessage ] );

	const isRunning = isActive || isStarting;
	const disabled =
		isRunning ||
		! eligibleCount ||
		isBusy ||
		isLoadingStatus ||
		hasStatusError;
	const isEmpty = ! eligibleCount && ! isLoadingStatus && ! hasStatusError;

	return (
		<div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
			<SettingHeading
				title={ title }
				description={
					isEmpty && emptyMessage ? (
						<>
							{ description }
							<span className="mt-1 block text-slate-600">
								{ emptyMessage }
							</span>
						</>
					) : (
						description
					)
				}
			/>
			<span className="shrink-0 self-start sm:self-auto">
				<button
					type="button"
					disabled={ disabled }
					onClick={ () =>
						confirm ? setIsModalOpen( true ) : start()
					}
					className={ `flex items-center justify-center gap-2 rounded-lg border-none px-4 py-2 text-sm font-medium shadow-xs whitespace-nowrap transition focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue focus-visible:ring-offset-2 ${ buttonClass } ${
						disabled
							? 'pointer-events-none opacity-50'
							: 'cursor-pointer'
					}` }
				>
					{ isRunning ? activeLabel : label }
					{ isRunning && (
						<TbLoader2
							className="size-4 animate-spin"
							aria-hidden
						/>
					) }
				</button>
			</span>
			{ confirm && (
				<Modal
					isOpen={ isModalOpen }
					onClose={ () => setIsModalOpen( false ) }
					onConfirm={ () =>
						start( undefined, {
							onSuccess: () => setIsModalOpen( false ),
						} )
					}
					title={ confirm.title }
					message={ confirm.message }
					confirmLabel={ confirm.confirmLabel }
					variant={ confirm.variant }
					cancelLabel={ __( 'Cancel', 'bili-media-offload' ) }
					isLoading={ isStarting }
				/>
			) }
		</div>
	);
};

/**
 * Offload Media and the Danger Zone tools of the selected provider.
 *
 * @param {Object}  props
 * @param {boolean} props.disabled Shows the tools disabled.
 */
export const OffloadTools = ( { disabled } ) => (
	<>
		{ disabled && (
			<p className="m-0 text-sm text-slate-600">
				{ __(
					'Connect and choose a bucket that can serve your media above to use these tools.',
					'bili-media-offload'
				) }
			</p>
		) }
		<fieldset
			disabled={ disabled }
			className={ `m-0 min-w-0 space-y-4 border-0 p-0 ${
				disabled ? 'opacity-50 grayscale' : ''
			}` }
		>
			<BulkOffload />
			<section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
				<h3 className="flex items-center gap-2 text-base font-medium text-red-600">
					<TbAlertTriangle
						className="size-6 text-red-600"
						aria-hidden
					/>
					{ __( 'Danger Zone', 'bili-media-offload' ) }
				</h3>
				<div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
					<TbAlertTriangle
						className="mt-0.5 size-5 shrink-0"
						aria-hidden
					/>
					<p>
						{ __(
							'Before you deactivate this plugin, bring your files back with “Delete Offloaded Files”, which also points your content at this server again. “Download Files to Server” only brings back the files.',
							'bili-media-offload'
						) }
					</p>
				</div>
				<BulkToolRow
					tool="download"
					title={ __(
						'Download Files to Server',
						'bili-media-offload'
					) }
					description={ __(
						'Downloads offloaded media files from the cloud storage back to this server.',
						'bili-media-offload'
					) }
					label={ __( 'Download Files', 'bili-media-offload' ) }
					activeLabel={ __( 'Downloading…', 'bili-media-offload' ) }
					errorMessage={ __(
						'Failed to start media download.',
						'bili-media-offload'
					) }
					doneMessage={ __(
						'Files downloaded to the server.',
						'bili-media-offload'
					) }
					emptyMessage={ __(
						'Nothing to download. The files of all offloaded media are on this server.',
						'bili-media-offload'
					) }
					buttonClass="bg-white text-slate-600 ring-1 ring-inset ring-slate-300"
					confirm={ {
						title: __(
							'Download files to server',
							'bili-media-offload'
						),
						message: __(
							'This will download all offloaded media from the cloud storage back to this server. Make sure the server has enough disk space. Are you sure you want to proceed?',
							'bili-media-offload'
						),
						confirmLabel: __(
							'Yes, download files',
							'bili-media-offload'
						),
						variant: 'primary',
					} }
				/>
				<SettingDivider />
				<BulkToolRow
					tool="delete_local"
					title={ __( 'Delete Local Files', 'bili-media-offload' ) }
					description={ __(
						'Deletes the local copies of offloaded media from the server.',
						'bili-media-offload'
					) }
					label={ __( 'Delete Local Files', 'bili-media-offload' ) }
					activeLabel={ __( 'Deleting…', 'bili-media-offload' ) }
					errorMessage={ __(
						'Failed to start local file deletion.',
						'bili-media-offload'
					) }
					doneMessage={ __(
						'Local files deleted.',
						'bili-media-offload'
					) }
					emptyMessage={ __(
						'Nothing to delete. No offloaded media has local files left.',
						'bili-media-offload'
					) }
					buttonClass="bg-red-600 text-white hover:bg-red-700"
					confirm={ {
						title: __( 'Delete local files', 'bili-media-offload' ),
						message: __(
							'This will delete the local files of all offloaded media from this server. Your media will be served only from the cloud storage. You can bring them back with Download Files to Server. We recommend taking a backup first.',
							'bili-media-offload'
						),
						confirmLabel: __(
							'Yes, delete local files',
							'bili-media-offload'
						),
					} }
				/>
				<SettingDivider />
				<BulkToolRow
					tool="delete"
					title={ __(
						'Delete Offloaded Files',
						'bili-media-offload'
					) }
					description={ __(
						'Deletes all offloaded files from the cloud storage. If a file is missing on this server, it is downloaded first.',
						'bili-media-offload'
					) }
					label={ __(
						'Delete Offloaded Files',
						'bili-media-offload'
					) }
					activeLabel={ __( 'Deleting…', 'bili-media-offload' ) }
					errorMessage={ __(
						'Failed to start media deletion.',
						'bili-media-offload'
					) }
					emptyMessage={ __(
						'Nothing to delete. No media is offloaded.',
						'bili-media-offload'
					) }
					buttonClass="bg-red-600 text-white hover:bg-red-700"
					confirm={ {
						title: __(
							'Delete all offloaded files',
							'bili-media-offload'
						),
						message: __(
							'This will delete all offloaded files from your cloud storage after securing local copies. We recommend taking a backup first.',
							'bili-media-offload'
						),
						confirmLabel: __(
							'Yes, delete files',
							'bili-media-offload'
						),
					} }
				/>
			</section>
		</fieldset>
	</>
);

// Shared panel parts, passed to `bilimo_offload_provider_panels` so other plugins' panels can reuse them.
const sharedPanelParts = {
	BucketPicker,
	CredentialsSection,
	OffloadTools,
	CurrentBucket,
	DeliveryStatus,
	UrlPreview,
	useCredentials,
	useDeliveryCheck,
	useEnablePublicAccess,
	useOffloadConnection,
};

/**
 * Provider choice: a change while the selected provider holds offloaded media brings those files back first.
 */
const ProviderSelect = () => {
	const { watch, setValue } = useFormContext();
	const service = watch( 'offload_setting.service' );
	const fetchCounts = useOffloadedCounts();
	const { hasOtherProvider, isActive, start, isStarting } = useOffloadBulkJob(
		'download',
		__( 'Failed to bring the files back.', 'bili-media-offload' )
	);
	const [ nextService, setNextService ] = useState( null );
	const labelOf = ( value ) =>
		providers.find( ( provider ) => provider.value === value )?.label ||
		value;

	const changeService = ( value ) =>
		setValue( 'offload_setting.service', value, { shouldDirty: true } );

	// Counts are read on each change, so media offloaded since the page loaded is seen.
	const onChange = async ( value ) => {
		const counts = await fetchCounts();
		if ( counts[ service ] > 0 ) {
			setNextService( value );
		} else {
			changeService( value );
		}
	};

	return (
		<>
			<Radio
				name="offload_setting.service"
				options={ providers }
				value={ service }
				onChange={ onChange }
			/>
			{ hasOtherProvider && (
				<div
					className="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700"
					role="status"
				>
					{ isActive || isStarting ? (
						<>
							<TbLoader2
								className="size-5 shrink-0 animate-spin"
								aria-hidden="true"
							/>
							<p className="m-0">
								{ __(
									'Bringing files back from the previous provider. You can offload once that is done.',
									'bili-media-offload'
								) }
							</p>
						</>
					) : (
						<>
							<TbAlertTriangle
								className="size-5 shrink-0"
								aria-hidden="true"
							/>
							<p className="m-0 flex-1">
								{ __(
									'Some files could not be brought back from the previous provider yet.',
									'bili-media-offload'
								) }
							</p>
							<button
								type="button"
								onClick={ () => start() }
								className="cursor-pointer rounded-md border border-amber-300 bg-white px-3 py-1 text-sm font-medium text-amber-700"
							>
								{ __( 'Try again', 'bili-media-offload' ) }
							</button>
						</>
					) }
				</div>
			) }
			<Modal
				isOpen={ null !== nextService }
				onClose={ () => setNextService( null ) }
				onConfirm={ () => {
					changeService( nextService );
					setNextService( null );
				} }
				title={ __( 'Change offload provider', 'bili-media-offload' ) }
				message={ sprintf(
					/* translators: 1: current provider name, 2: new provider name. */
					__(
						'Media is offloaded to %1$s. Changing to %2$s brings those files back to this server first; the copies in %1$s are kept. You can offload to %2$s once that is done.',
						'bili-media-offload'
					),
					labelOf( service ),
					labelOf( nextService )
				) }
				confirmLabel={ __( 'Change provider', 'bili-media-offload' ) }
				cancelLabel={ __( 'Cancel', 'bili-media-offload' ) }
			/>
		</>
	);
};

/**
 * Offload screen.
 *
 * @param {Object} props
 * @param {Object} props.panels Built-in providers' settings panels: service identifier => component.
 */
const Offload = ( { panels: builtInPanels } ) => {
	const { watch } = useFormContext();
	const offload = watch( 'offload' );
	const offloadType = watch( 'offload_setting.service' );

	// Filtered once, so a panel component keeps its identity (and state) across renders.
	const panels = useMemo(
		() =>
			/**
			 * Filters the settings panel of each provider; a panel gets the general settings as children.
			 *
			 * @since 1.0.0
			 *
			 * @param {Object} panels Service identifier => component.
			 * @param {Object} parts  Shared components and hooks: BucketPicker, CredentialsSection, useCredentials, OffloadTools, CurrentBucket, DeliveryStatus, UrlPreview, useDeliveryCheck, useEnablePublicAccess, useOffloadConnection.
			 */
			applyFilters(
				'bilimo_offload_provider_panels',
				builtInPanels,
				sharedPanelParts
			),
		[ builtInPanels ]
	);
	const Panel = offload ? panels[ offloadType ] : null;

	const generalSettings = (
		<>
			<h3 className="flex items-center gap-2 text-base font-medium text-slate-900">
				<RiUploadCloud2Line className="size-6 text-wp-blue" />
				{ __( 'Offload Media', 'bili-media-offload' ) }
			</h3>

			<div className="flex items-center justify-between gap-2">
				<SettingHeading
					title={ __( 'Enable Offloading', 'bili-media-offload' ) }
					description={ __(
						'Offload your media to cloud storage.',
						'bili-media-offload'
					) }
				/>
				<Switch
					name="offload"
					ariaLabel={ __(
						'Enable offloading',
						'bili-media-offload'
					) }
				/>
			</div>

			{ offload && (
				<>
					<SettingDivider />
					<div className="flex flex-col gap-2">
						<SettingHeading
							title={ __(
								'Offload Provider',
								'bili-media-offload'
							) }
							description={ __(
								'Choose your preferred Offload service provider.',
								'bili-media-offload'
							) }
						/>
						<ProviderSelect />
					</div>
				</>
			) }
		</>
	);

	return (
		<div className="relative space-y-4 font-sans text-slate-800 antialiased">
			{ Panel ? (
				<Panel>{ generalSettings }</Panel>
			) : (
				<section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
					{ generalSettings }
				</section>
			) }
		</div>
	);
};

export default Offload;
